<?php

declare(strict_types=1);

namespace App\Models;

class SubscriptionPlan extends Model
{
    protected $casts = ['modules' => 'array', 'is_active' => 'boolean'];
}
