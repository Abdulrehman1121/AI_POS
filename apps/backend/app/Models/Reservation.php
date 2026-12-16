<?php

declare(strict_types=1);

namespace App\Models;

class Reservation extends RestaurantModel
{
    protected $casts = ['starts_at' => 'datetime', 'ends_at' => 'datetime'];
}
