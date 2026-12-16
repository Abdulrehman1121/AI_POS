<?php

declare(strict_types=1);

namespace App\Models;

class ActivityNotification extends RestaurantModel
{
    protected $casts = ['data' => 'array', 'read_at' => 'datetime', 'acknowledged_at' => 'datetime'];
}
