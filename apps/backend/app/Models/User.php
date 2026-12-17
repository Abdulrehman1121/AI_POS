<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected $fillable = [
        'name', 'email', 'password', 'restaurant_id', 'branch_id', 'role_id', 'public_id',
        'staff_code', 'phone', 'locale', 'pin_hash', 'is_active', 'failed_login_attempts',
        'locked_until', 'last_login_at', 'two_factor_secret', 'two_factor_confirmed_at', 'recovery_codes',
    ];

    protected $hidden = [
        'muted_notice_types', 'password', 'remember_token', 'pin_hash', 'two_factor_secret', 'recovery_codes',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'muted_notice_types' => 'array',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'two_factor_secret' => 'encrypted',
            'recovery_codes' => 'encrypted:array',
        ];
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function isPlatformAdmin(): bool
    {
        return $this->role?->slug === 'platform_admin';
    }

    /** @return list<string> */
    public function permissionSlugs(): array
    {
        $this->loadMissing('role.permissions');

        return $this->role?->permissions->pluck('slug')->all() ?? [];
    }

    public function hasPermission(string $slug): bool
    {
        if ($this->isPlatformAdmin()) {
            return true;
        }

        return in_array($slug, $this->permissionSlugs(), true);
    }
}
