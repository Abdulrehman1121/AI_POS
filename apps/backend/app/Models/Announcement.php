<?php

declare(strict_types=1);

namespace App\Models;

class Announcement extends Model
{
    protected $casts = ['is_active' => 'boolean', 'starts_at' => 'datetime', 'ends_at' => 'datetime'];
}
