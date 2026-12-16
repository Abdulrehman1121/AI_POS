<?php

declare(strict_types=1);

namespace App\Models;

class Role extends Model
{
    public function permissions(): \Illuminate\Database\Eloquent\Relations\BelongsToMany { return $this->belongsToMany(Permission::class); }
}
