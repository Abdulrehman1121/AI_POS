<?php

declare(strict_types=1);

namespace App\Models;

class Invoice extends RestaurantModel
{
    protected $casts = ['prices_include_tax' => 'boolean', 'snapshot' => 'array', 'finalized_at' => 'datetime', 'voided_at' => 'datetime'];

    public function lines(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(InvoiceLine::class); }
    public function payments(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(Payment::class); }
    public function order(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(Order::class); }
}
