<?php

declare(strict_types=1);

namespace App\Models;

class OutboxEvent extends RestaurantModel
{
    protected $casts = ['payload' => 'array'];
}
