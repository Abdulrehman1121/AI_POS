<?php

declare(strict_types=1);

namespace App\Models;

class InventoryMovement extends RestaurantModel
{
    protected $casts = ['lot_allocations' => 'array'];
}
