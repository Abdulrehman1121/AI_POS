<?php

declare(strict_types=1);

namespace App\Models;

class Promotion extends RestaurantModel
{
    protected $casts = ['product_ids' => 'array', 'category_ids' => 'array', 'branch_ids' => 'array', 'auto_apply' => 'boolean', 'stackable' => 'boolean', 'is_active' => 'boolean', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];
}
