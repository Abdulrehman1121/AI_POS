<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\SoftDeletes;
class Restaurant extends Model
{
    use SoftDeletes;

    protected $casts = ['languages' => 'array', 'onboarding' => 'array', 'branding' => 'array', 'is_demo' => 'boolean', 'trial_ends_at' => 'datetime', 'subscription_ends_at' => 'datetime', 'grace_ends_at' => 'datetime'];

    public function branches(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(Branch::class); }
    public function users(): \Illuminate\Database\Eloquent\Relations\HasMany { return $this->hasMany(User::class); }
}
