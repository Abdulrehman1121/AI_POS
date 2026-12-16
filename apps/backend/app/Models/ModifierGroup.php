<?php

declare(strict_types=1);

namespace App\Models;

class ModifierGroup extends RestaurantModel
{
    public function modifiers(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(Modifier::class); }
}
