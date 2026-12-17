<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_sessions', function (Blueprint $table) {
            $table->foreignId('variance_reviewed_by')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('variance_reviewed_at')->nullable();
            $table->string('variance_review_note')->nullable();
        });
        Schema::table('cash_movements', function (Blueprint $table) {
            $table->uuid('idempotency_key')->nullable();
            $table->unique(['cash_session_id', 'idempotency_key'], 'cash_movement_session_key');
        });
        $permission = DB::table('permissions')->insertGetId([
            'slug' => 'registers.review', 'group' => 'Payments', 'description' => 'Review closed register variances',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $roles = DB::table('roles')->whereNull('restaurant_id')->where('is_system', true)->whereIn('slug', [
            'platform_admin', 'owner', 'general_manager', 'branch_manager', 'accountant',
        ])->pluck('id');
        DB::table('permission_role')->insert($roles->map(fn ($role) => ['role_id' => $role, 'permission_id' => $permission])->all());
    }

    public function down(): void
    {
        DB::table('permissions')->where('slug', 'registers.review')->delete();
        Schema::table('cash_movements', function (Blueprint $table) {
            $table->dropUnique('cash_movement_session_key');
            $table->dropColumn('idempotency_key');
        });
        Schema::table('cash_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('variance_reviewed_by');
            $table->dropColumn(['variance_reviewed_at', 'variance_review_note']);
        });
    }
};
