<?php

declare(strict_types=1);

namespace App\Models;

class CashSession extends RestaurantModel
{
    protected $casts = ['opened_at' => 'datetime', 'closed_at' => 'datetime'];

    public function movements(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(CashMovement::class); }
}
