<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ModifierGroup extends RestaurantModel
{
    public function products(): BelongsToMany
    {
        return $this->belongsToMany(Product::class);
    }

    public function activeModifiers(): HasMany
    {
        return $this->modifiers()->where('is_active', true)->orderBy('sort')->orderBy('id');
    }

    public function minimumSelections(): int
    {
        return max((int) $this->min_select, $this->selection === 'required' ? 1 : 0);
    }

    public function modifiers(): HasMany
    {
        return $this->hasMany(Modifier::class);
    }
}
