<?php

declare(strict_types=1);

namespace App\Models;

class Branch extends RestaurantModel
{
    protected $casts = ['hours' => 'array', 'is_active' => 'boolean', 'accepts_remote_orders' => 'boolean'];

    public function restaurant(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(Restaurant::class); }
    public function floors(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(Floor::class); }
    public function tables(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(DiningTable::class); }
}
