<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\OutboxEvent;
use Illuminate\Support\Facades\DB;

final class OutboxService
{
    /** @param  array<string, mixed>  $payload */
    public function record(int $restaurantId, ?int $branchId, string $type, array $payload): OutboxEvent
    {
        return DB::transaction(function () use ($restaurantId, $branchId, $type, $payload) {
            $cursor = DB::table('outbox_sequences')->where('restaurant_id', $restaurantId);
            if (! $cursor->exists()) {
                DB::table('outbox_sequences')->insertOrIgnore(['restaurant_id' => $restaurantId, 'last_sequence' => 0]);
            }
            $next = (int) $cursor->lockForUpdate()->value('last_sequence') + 1;
            $cursor->update(['last_sequence' => $next]);

            return OutboxEvent::withoutGlobalScopes()->create([
                'restaurant_id' => $restaurantId,
                'branch_id' => $branchId,
                'sequence' => $next,
                'type' => $type,
                'payload' => $payload,
                'status' => 'pending',
                'available_at' => now(),
            ]);
        }, 3);
    }
}
