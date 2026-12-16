<?php

declare(strict_types=1);

namespace App\Models;

class DiningTable extends RestaurantModel
{
    protected $casts = ['qr_revoked' => 'boolean'];

    public function floor(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(Floor::class); }
    public function sessions(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(TableSession::class); }
    public function waiter(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(User::class, 'assigned_waiter_id'); }
}
