<?php

declare(strict_types=1);

namespace App\Models;

class FeatureFlag extends Model
{
    protected $casts = ['payload' => 'array', 'enabled' => 'boolean'];
}
