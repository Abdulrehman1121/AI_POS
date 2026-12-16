<?php

declare(strict_types=1);

namespace App\Models;

class OrderItem extends RestaurantModel
{
    protected $casts = ['deducted_at' => 'datetime'];

    public function modifiers(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(OrderItemModifier::class); }
    public function product(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(Product::class); }
    public function order(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(Order::class); }
}
