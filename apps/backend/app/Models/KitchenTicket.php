<?php

declare(strict_types=1);

namespace App\Models;

class KitchenTicket extends RestaurantModel
{
    public function items(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(KitchenTicketItem::class); }
    public function station(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(KitchenStation::class, 'station_id'); }
    public function order(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(Order::class); }
}
