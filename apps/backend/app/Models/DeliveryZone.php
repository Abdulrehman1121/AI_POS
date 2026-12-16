<?php

declare(strict_types=1);

namespace App\Models;

class DeliveryZone extends RestaurantModel
{
    protected $casts = ['areas' => 'array', 'is_active' => 'boolean'];
}
