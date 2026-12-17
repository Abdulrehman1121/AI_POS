<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class CashSession extends RestaurantModel
{
    protected $casts = ['opened_at' => 'datetime', 'closed_at' => 'datetime', 'variance_reviewed_at' => 'datetime'];

    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class);
    }
}
