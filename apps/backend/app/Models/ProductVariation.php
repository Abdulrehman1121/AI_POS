<?php

declare(strict_types=1);

namespace App\Models;

class ProductVariation extends Model
{
    public $timestamps = false;

    protected $casts = ['is_active' => 'boolean', 'is_default' => 'boolean'];
}
