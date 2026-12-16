<?php

declare(strict_types=1);

namespace App\Models;

class AuditLog extends RestaurantModel
{
    protected $casts = ['context' => 'array'];
}
