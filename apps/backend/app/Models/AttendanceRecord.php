<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AttendanceRecord extends RestaurantModel
{
    protected $hidden = ['clock_key'];

    protected $casts = ['started_at' => 'datetime', 'ended_at' => 'datetime'];

    public function employee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id')->withTrashed();
    }
}
