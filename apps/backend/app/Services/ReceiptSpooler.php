<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Invoice;
use App\Models\PrinterDevice;
use App\Models\PrintJob;
use App\Models\Restaurant;
use App\Support\DomainException;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

final class ReceiptSpooler
{
    public static function isLocalPrinter(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        [$first, $second] = explode('.', $address);

        return $first === '10' || ($first === '172' && (int) $second >= 16 && (int) $second <= 31)
            || ($first === '192' && $second === '168');
    }

    public function enqueue(Invoice $invoice, PrinterDevice $printer): PrintJob
    {
        return DB::transaction(function () use ($invoice, $printer) {
            $locked = Invoice::query()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'paid' || ! $locked->finalized_at) {
                throw new DomainException('Only paid invoices can be queued for printing.');
            }
            if (! $printer->is_active || (int) $printer->branch_id !== (int) $locked->branch_id
                || (int) $printer->restaurant_id !== (int) $locked->restaurant_id) {
                throw new DomainException('Select an active printer for this branch.');
            }

            return PrintJob::query()->firstOrCreate(
                ['restaurant_id' => $locked->restaurant_id, 'printer_id' => $printer->id, 'dedupe_key' => 'receipt:'.$locked->id],
                ['kind' => 'receipt', 'payload' => $this->receipt($locked), 'status' => 'queued'],
            );
        }, 3);
    }

    public function dispatchNext(): ?PrintJob
    {
        $job = DB::transaction(function () {
            $record = PrintJob::query()->where('kind', 'receipt')->where('status', 'queued')->orderBy('id')->lockForUpdate()->first();
            if ($record) {
                $record->update(['status' => 'sending', 'attempts' => (int) $record->attempts + 1]);
            }

            return $record;
        }, 3);
        if (! $job) {
            return null;
        }

        $printer = PrinterDevice::query()->where('restaurant_id', $job->restaurant_id)->where('is_active', true)->find($job->printer_id);
        if (! $printer || ! self::isLocalPrinter((string) $printer->host) || (int) $printer->port !== 9100) {
            $job->update(['status' => 'failed', 'last_error' => 'Printer configuration is missing or invalid.']);

            return $job;
        }

        $socket = @stream_socket_client('tcp://'.$printer->host.':9100', $errno, $error, 3);
        if ($socket === false) {
            $job->update(['status' => 'failed', 'last_error' => 'Could not connect to the printer.']);

            return $job;
        }
        stream_set_timeout($socket, 3);
        $payload = "\x1b@".$job->payload."\n\n\n\x1dV\x00";
        $sent = 0;
        try {
            while ($sent < strlen($payload)) {
                $written = @fwrite($socket, substr($payload, $sent));
                if (! $written) {
                    $job->update(['status' => 'uncertain', 'last_error' => 'The printer connection closed during delivery.']);

                    return $job;
                }
                $sent += $written;
            }
            $job->update(['status' => 'sent', 'last_error' => null]);
        } finally {
            fclose($socket);
        }

        return $job;
    }

    private function receipt(Invoice $invoice): string
    {
        $restaurant = Restaurant::query()->findOrFail($invoice->restaurant_id);
        $currency = $restaurant->currency;
        $safe = fn (string $value) => preg_replace('/[^\x20-\x7e]/', '?', $value);
        $lines = [
            $safe($restaurant->name), $safe($invoice->number), $safe((string) $invoice->party_label),
            $invoice->finalized_at->setTimezone($restaurant->timezone)->format('Y-m-d H:i'), '',
        ];
        foreach ($invoice->lines()->get() as $line) {
            $lines[] = $line->qty.' x '.$safe($line->description).'  '.Money::format((int) $line->line_total_minor, $currency);
        }
        $lines[] = 'Paid total: '.Money::format((int) $invoice->total_minor, $currency);

        return implode("\n", $lines);
    }
}
