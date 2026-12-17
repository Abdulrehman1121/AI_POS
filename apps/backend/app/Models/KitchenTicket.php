<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class KitchenTicket extends RestaurantModel
{
    protected $casts = ['started_at' => 'datetime', 'ready_at' => 'datetime'];

    public function items(): HasMany
    {
        return $this->hasMany(KitchenTicketItem::class);
    }

    public function station(): BelongsTo
    {
        return $this->belongsTo(KitchenStation::class, 'station_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
