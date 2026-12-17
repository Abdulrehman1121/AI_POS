<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->json('muted_notice_types')->nullable());
        Schema::table('service_requests', fn (Blueprint $table) => $table->index(['status', 'escalated_at', 'created_at'], 'service_requests_escalation_pending'));
    }

    public function down(): void
    {
        Schema::table('service_requests', fn (Blueprint $table) => $table->dropIndex('service_requests_escalation_pending'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('muted_notice_types'));
    }
};
