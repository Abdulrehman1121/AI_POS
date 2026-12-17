<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->uuid('request_key')->nullable();
            $table->char('request_hash', 64)->nullable();
            $table->unique(['purchase_order_id', 'request_key'], 'goods_receipts_purchase_request_unique');
        });
    }

    public function down(): void
    {
        Schema::table('goods_receipts', function (Blueprint $table) {
            $table->dropUnique('goods_receipts_purchase_request_unique');
            $table->dropColumn(['request_key', 'request_hash']);
        });
    }
};
