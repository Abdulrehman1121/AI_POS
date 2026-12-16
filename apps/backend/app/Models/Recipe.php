<?php

declare(strict_types=1);

namespace App\Models;

class Recipe extends RestaurantModel
{
    public function items(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(RecipeItem::class); }
}
