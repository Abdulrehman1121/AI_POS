<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('supplier_payments', function (Blueprint $table) {
            $table->foreignId('purchase_order_id')->nullable()->constrained()->restrictOnDelete();
            $table->uuid('request_key')->nullable();
            $table->unique(['purchase_order_id', 'request_key'], 'supplier_payments_purchase_request_unique');
        });
    }

    public function down(): void
    {
        Schema::table('supplier_payments', function (Blueprint $table) {
            $table->dropUnique('supplier_payments_purchase_request_unique');
            $table->dropConstrainedForeignId('purchase_order_id');
            $table->dropColumn('request_key');
        });
    }
};
