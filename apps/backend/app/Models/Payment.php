<?php

declare(strict_types=1);

namespace App\Models;

class Payment extends RestaurantModel
{
    protected $casts = ['verified_at' => 'datetime'];
}
