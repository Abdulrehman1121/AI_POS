<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_branch_prices', function (Blueprint $table) {
            $table->foreignId('station_id')->nullable()->constrained('kitchen_stations')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('product_branch_prices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('station_id');
        });
    }
};
