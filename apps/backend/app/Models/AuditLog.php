<?php

declare(strict_types=1);

namespace App\Models;

class AuditLog extends RestaurantModel
{
    public const UPDATED_AT = null;

    protected $casts = ['context' => 'array'];
}
