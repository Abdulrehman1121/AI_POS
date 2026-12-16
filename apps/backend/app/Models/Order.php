<?php

declare(strict_types=1);

namespace App\Models;

class Order extends RestaurantModel
{
    protected $casts = ['prices_include_tax' => 'boolean', 'scheduled_for' => 'datetime'];

    public function items(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(OrderItem::class); }
    public function invoices(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(Invoice::class); }
    public function table(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(DiningTable::class, 'dining_table_id'); }
    public function session(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(TableSession::class, 'table_session_id'); }
    public function history(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(OrderStatusHistory::class); }
}
