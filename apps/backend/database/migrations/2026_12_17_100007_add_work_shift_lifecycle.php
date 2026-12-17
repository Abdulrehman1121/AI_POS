<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_shifts', function (Blueprint $table) {
            $table->timestamp('cancelled_at')->nullable();
            $table->uuid('request_key')->nullable();
            $table->char('request_hash', 64)->nullable();
            $table->unique(['user_id', 'request_key'], 'work_shifts_user_request_unique');
            $table->index(['user_id', 'cancelled_at', 'starts_at'], 'work_shifts_employee_start');
        });
    }

    public function down(): void
    {
        Schema::table('work_shifts', function (Blueprint $table) {
            $table->dropUnique('work_shifts_user_request_unique');
            $table->dropIndex('work_shifts_employee_start');
            $table->dropColumn(['cancelled_at', 'request_key', 'request_hash']);
        });
    }
};
