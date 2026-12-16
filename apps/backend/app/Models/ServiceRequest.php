<?php

declare(strict_types=1);

namespace App\Models;

class ServiceRequest extends RestaurantModel
{
    protected $casts = ['accepted_at' => 'datetime', 'completed_at' => 'datetime', 'escalated_at' => 'datetime'];
}
