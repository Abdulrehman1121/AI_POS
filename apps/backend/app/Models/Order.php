<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends RestaurantModel
{
    protected $hidden = ['fulfillment_details', 'pickup_token'];

    protected $casts = ['prices_include_tax' => 'boolean', 'scheduled_for' => 'datetime', 'fulfillment_details' => 'encrypted:array'];

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'dining_table_id');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(TableSession::class, 'table_session_id');
    }

    public function history(): HasMany
    {
        return $this->hasMany(OrderStatusHistory::class);
    }
}
