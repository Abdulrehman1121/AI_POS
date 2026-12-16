<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\OutboxEvent;

final class OutboxService
{
    /** @param  array<string, mixed>  $payload */
    public function record(int $restaurantId, ?int $branchId, string $type, array $payload): OutboxEvent
    {
        $sequence = (int) OutboxEvent::withoutGlobalScopes()
            ->where('restaurant_id', $restaurantId)
            ->lockForUpdate()
            ->max('sequence');

        return OutboxEvent::withoutGlobalScopes()->create([
            'restaurant_id' => $restaurantId,
            'branch_id' => $branchId,
            'sequence' => $sequence + 1,
            'type' => $type,
            'payload' => $payload,
            'status' => 'pending',
            'available_at' => now(),
        ]);
    }
}
