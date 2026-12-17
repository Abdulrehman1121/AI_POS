<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('loyalty_accounts', fn (Blueprint $table) => $table->bigInteger('points_balance')->default(0)->change());
        Schema::table('loyalty_transactions', fn (Blueprint $table) => $table->bigInteger('points')->change());
    }

    public function down(): void
    {
        Schema::table('loyalty_accounts', fn (Blueprint $table) => $table->integer('points_balance')->default(0)->change());
        Schema::table('loyalty_transactions', fn (Blueprint $table) => $table->integer('points')->change());
    }
};
