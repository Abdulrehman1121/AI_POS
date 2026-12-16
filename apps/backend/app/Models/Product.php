<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
class Product extends RestaurantModel
{
    use SoftDeletes;

    protected $casts = ['allergens' => 'array', 'is_active' => 'boolean', 'is_featured' => 'boolean', 'is_new' => 'boolean', 'sold_out' => 'boolean', 'is_combo' => 'boolean'];

    public function category(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(MenuCategory::class, 'category_id'); }
    public function station(): \Illuminate\Database\Eloquent\Relations\BelongsTo { return $this->belongsTo(KitchenStation::class, 'station_id'); }
    public function translations(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(ProductTranslation::class); }
    public function variations(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(ProductVariation::class); }
    public function modifierGroups(): \Illuminate\Database\Eloquent\Relations\BelongsToMany { return $this->belongsToMany(ModifierGroup::class); }
    public function recipes(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(Recipe::class); }
}
