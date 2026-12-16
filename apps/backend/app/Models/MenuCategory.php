<?php

declare(strict_types=1);

namespace App\Models;

class MenuCategory extends RestaurantModel
{
    protected $casts = ['is_active' => 'boolean'];

    public function products(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(Product::class, 'category_id'); }
    public function children(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(MenuCategory::class, 'parent_id'); }
}
