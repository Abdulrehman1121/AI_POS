<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('kitchen_tickets', function (Blueprint $table) {
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->index(['restaurant_id', 'branch_id', 'created_at'], 'kitchen_tickets_branch_created');
        });
    }

    public function down(): void
    {
        Schema::table('kitchen_tickets', function (Blueprint $table) {
            $table->dropIndex('kitchen_tickets_branch_created');
            $table->dropColumn(['started_at', 'ready_at']);
        });
    }
};
