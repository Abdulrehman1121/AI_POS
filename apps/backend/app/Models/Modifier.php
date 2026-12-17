<?php

declare(strict_types=1);

namespace App\Models;

class Modifier extends Model
{
    public $timestamps = false;

    protected $casts = ['is_active' => 'boolean'];
}
