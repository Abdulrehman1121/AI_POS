<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->uuid('clock_key')->nullable();
            $table->unique(['user_id', 'clock_key'], 'attendance_user_clock_unique');
        });
        $permissionId = DB::table('permissions')->insertGetId([
            'slug' => 'attendance.self', 'group' => 'Staff', 'description' => 'Record personal attendance',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $slugs = ['platform_admin', 'owner', 'general_manager', 'branch_manager', 'cashier', 'waiter', 'receptionist',
            'chef', 'kitchen_staff', 'inventory_manager', 'purchasing_manager', 'accountant', 'delivery_staff', 'cleaning_staff', 'marketing_manager'];
        $roles = DB::table('roles')->whereNull('restaurant_id')->where('is_system', true)->whereIn('slug', $slugs)->pluck('id');
        DB::table('permission_role')->insert($roles->map(fn ($role) => ['role_id' => $role, 'permission_id' => $permissionId])->all());
    }

    public function down(): void
    {
        DB::table('permissions')->where('slug', 'attendance.self')->delete();
        Schema::table('attendance_records', function (Blueprint $table) {
            $table->dropUnique('attendance_user_clock_unique');
            $table->dropColumn('clock_key');
        });
    }
};
