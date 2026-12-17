<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->unsignedSmallInteger('loyalty_rate')->nullable());
        Schema::table('loyalty_transactions', function (Blueprint $table) {
            $table->index(['loyalty_account_id', 'reference_id', 'reason'], 'loyalty_transactions_order_award');
        });
    }

    public function down(): void
    {
        Schema::table('loyalty_transactions', fn (Blueprint $table) => $table->dropIndex('loyalty_transactions_order_award'));
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('loyalty_rate'));
    }
};
