<?php

declare(strict_types=1);

namespace App\Models;

class Expense extends RestaurantModel
{
    protected $casts = ['spent_on' => 'date', 'recurring' => 'boolean', 'approved_at' => 'datetime'];
}
