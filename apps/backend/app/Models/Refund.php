<?php

declare(strict_types=1);

namespace App\Models;

class Refund extends RestaurantModel
{
    protected $casts = ['food_prepared' => 'boolean', 'restore_stock' => 'boolean'];
}
