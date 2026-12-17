<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('outbox_sequences', function (Blueprint $table) {
            $table->foreignId('restaurant_id')->primary()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('last_sequence');
        });
        DB::table('outbox_sequences')->insertUsing(['restaurant_id', 'last_sequence'],
            DB::table('outbox_events')->selectRaw('restaurant_id, MAX(sequence)')->groupBy('restaurant_id'));

        Schema::create('archived_edge_orders', function (Blueprint $table) {
            $table->id();
            $table->uuid('source_id');
            $table->unsignedBigInteger('sequence');
            $table->uuid('order_public_id');
            $table->string('number', 64);
            $table->unsignedBigInteger('total_minor');
            $table->string('channel', 24);
            $table->string('checksum', 64);
            $table->timestamp('received_at');
            $table->unique(['source_id', 'sequence']);
            $table->unique(['source_id', 'order_public_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('archived_edge_orders');
        Schema::dropIfExists('outbox_sequences');
    }
};
