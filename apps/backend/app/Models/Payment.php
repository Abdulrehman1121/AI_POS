<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class Payment extends RestaurantModel
{
    protected $casts = ['verified_at' => 'datetime'];

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }
}
