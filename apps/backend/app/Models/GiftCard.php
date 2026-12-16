<?php

declare(strict_types=1);

namespace App\Models;

class GiftCard extends RestaurantModel
{
    protected $casts = ['is_active' => 'boolean', 'expires_at' => 'datetime'];
}
