<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\OutboxEvent;
use App\Models\Restaurant;
use App\Support\DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Throwable;

final class EdgeOrderArchive
{
    /** @param list<array<string, mixed>> $events */
    public function receive(string $source, array $events): array
    {
        usort($events, fn (array $first, array $second) => $first['sequence'] <=> $second['sequence']);

        return DB::transaction(function () use ($source, $events) {
            foreach ($events as $event) {
                $payload = [
                    'source_id' => $source,
                    'sequence' => (int) $event['sequence'],
                    'order_public_id' => $event['public_id'],
                    'number' => $event['number'],
                    'total_minor' => (int) $event['total_minor'],
                    'channel' => $event['channel'],
                ];
                $checksum = hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
                DB::table('archived_edge_orders')->insertOrIgnore($payload + ['checksum' => $checksum, 'received_at' => now()]);
                $saved = DB::table('archived_edge_orders')->where('source_id', $source)->where('sequence', $payload['sequence'])
                    ->lockForUpdate()->first();
                if (! $saved || ! hash_equals($saved->checksum, $checksum)) {
                    throw new DomainException('The archive already contains different data for this order or sequence.', 409);
                }
            }

            return array_map('intval', array_column($events, 'sequence'));
        }, 3);
    }

    public function send(Restaurant $restaurant): int
    {
        $destination = (string) config('edge_sync.destination');
        $source = (string) config('edge_sync.source_id');
        $token = (string) config('edge_sync.token');
        if (! str_starts_with($destination, 'https://') || ! filter_var($destination, FILTER_VALIDATE_URL)
            || ! Str::isUuid($source) || strlen($token) < 32) {
            throw new DomainException('Configure a trusted HTTPS archive, source UUID and archive token.');
        }
        $jobs = OutboxEvent::query()->where('restaurant_id', $restaurant->id)->where('type', 'order.placed')
            ->where('status', 'pending')->where('available_at', '<=', now())->orderBy('sequence')->limit(50)->get();
        if ($jobs->isEmpty()) {
            return 0;
        }
        $events = $jobs->map(fn (OutboxEvent $job) => ['sequence' => (int) $job->sequence] + collect($job->payload)
            ->only(['public_id', 'number', 'total_minor', 'channel'])->all())->all();
        $ids = array_column($events, 'sequence');

        try {
            $response = Http::withToken($token)->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(8)
                ->post(rtrim($destination, '/').'/api/edge-sync/orders', ['source_id' => $source, 'events' => $events]);
            if (! $response->successful() || $response->json('accepted') !== $ids) {
                throw new DomainException('The archive did not acknowledge this batch.');
            }
        } catch (Throwable $exception) {
            foreach ($jobs as $job) {
                $attempts = min(65535, (int) $job->attempts + 1);
                OutboxEvent::query()->whereKey($job->id)->where('status', 'pending')->update([
                    'attempts' => $attempts, 'available_at' => now()->addSeconds(min(900, 2 ** min($attempts, 10))),
                    'last_error' => 'The archive did not acknowledge the batch.',
                ]);
            }
            throw new DomainException('Order summaries remain queued for retry.', 503);
        }

        return OutboxEvent::query()->whereKey($jobs->modelKeys())->where('status', 'pending')
            ->update(['status' => 'sent', 'last_error' => null]);
    }
}
