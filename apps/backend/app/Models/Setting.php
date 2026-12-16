<?php

declare(strict_types=1);

namespace App\Models;

class Setting extends Model
{
    protected $casts = ['value' => 'array', 'is_secret' => 'boolean'];
}
