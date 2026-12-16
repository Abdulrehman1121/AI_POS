<?php

declare(strict_types=1);

namespace App\Models;

class TableSession extends RestaurantModel
{
    protected $hidden = ["pin_hash"];
    protected $casts = ['opened_at' => 'datetime', 'expires_at' => 'datetime', 'closed_at' => 'datetime', 'pin_locked_until' => 'datetime'];

    public function table(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(DiningTable::class, 'dining_table_id'); }
    public function devices(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(SessionDevice::class); }
    public function orders(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(Order::class); }
}
