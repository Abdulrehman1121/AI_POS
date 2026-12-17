<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Support\PermissionCatalog;
use Illuminate\Database\Seeder;
use RuntimeException;

class SystemRoleSeeder extends Seeder
{
    public function run(): void
    {
        foreach (PermissionCatalog::permissions() as $permission) {
            Permission::updateOrCreate(['slug' => $permission['slug']], $permission);
        }
        foreach (PermissionCatalog::roles() as $slug => $permissions) {
            $role = Role::firstOrCreate(['slug' => $slug], [
                'name' => str_replace('_', ' ', $slug),
                'is_system' => true,
            ]);
            if (! $role->is_system || $role->restaurant_id !== null) {
                throw new RuntimeException('A system role name is already in use.');
            }
            $role->permissions()->sync(Permission::query()->whereIn('slug', $permissions)->pluck('id'));
        }
    }
}
