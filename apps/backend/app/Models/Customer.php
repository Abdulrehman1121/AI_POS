<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
class Customer extends RestaurantModel
{
    use SoftDeletes;

    protected $casts = ['birthday' => 'date'];

    public function loyalty(): \Illuminate\Database\Eloquent\Relations\HasOne { return $this->hasOne(LoyaltyAccount::class); }
    public function addresses(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(CustomerAddress::class); }
}
