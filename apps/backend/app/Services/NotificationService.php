<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ActivityNotification;

final class NotificationService
{
    public const OPTIONAL_TOPICS = [
        'order.placed' => 'New orders',
        'order.ready' => 'Orders ready',
        'service.requested' => 'New service requests',
        'stock.low' => 'Low stock',
        'stock.expiring' => 'Stock approaching expiry',
    ];

    /** @param  array<string, mixed>  $data */
    public function send(?int $restaurantId, ?int $branchId, string $type, string $title, ?string $body = null, string $severity = 'info', ?string $role = null, array $data = []): ActivityNotification
    {
        return ActivityNotification::withoutGlobalScopes()->create([
            'restaurant_id' => $restaurantId,
            'branch_id' => $branchId,
            'audience' => 'staff',
            'role_slug' => $role,
            'type' => $type,
            'severity' => $severity,
            'title' => $title,
            'body' => $body,
            'data' => $data,
        ]);
    }
}
