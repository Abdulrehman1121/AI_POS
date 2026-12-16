<?php

declare(strict_types=1);

namespace App\Models;

class Ingredient extends RestaurantModel
{
    public function unit(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(Unit::class); }
}
