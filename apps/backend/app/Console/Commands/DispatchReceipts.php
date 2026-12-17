<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\ReceiptSpooler;
use Illuminate\Console\Command;

class DispatchReceipts extends Command
{
    protected $signature = 'receipts:dispatch {--limit=20 : Maximum jobs to claim}';

    protected $description = 'Send queued receipts to branch LAN printers';

    public function handle(ReceiptSpooler $spooler): int
    {
        $limit = max(1, min(100, (int) $this->option('limit')));
        for ($index = 0; $index < $limit; $index++) {
            $job = $spooler->dispatchNext();
            if (! $job) {
                break;
            }
            $this->line('Receipt job '.$job->id.' '.$job->status);
        }

        return self::SUCCESS;
    }
}
