<?php

declare(strict_types=1);

namespace App\Models;

class WaitingEntry extends RestaurantModel
{
    protected $casts = ['seated_at' => 'datetime'];
}
