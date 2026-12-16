<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('phone', 32)->nullable();
            $table->string('email')->nullable();
            $table->string('payment_terms', 64)->nullable();
            $table->integer('balance_minor')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->string('number', 32);
            $table->string('status', 24)->default('draft');
            $table->unsignedInteger('total_minor')->default(0);
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'number']);
        });

        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('purchase_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity_base');
            $table->unsignedInteger('unit_cost_minor');
            $table->unsignedInteger('line_total_minor');
        });

        Schema::create('goods_receipts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('purchase_order_id')->constrained()->restrictOnDelete();
            $table->foreignId('location_id')->constrained('inventory_locations')->restrictOnDelete();
            $table->string('number', 32);
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('received_at');
            $table->timestamps();
        });

        Schema::create('goods_receipt_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goods_receipt_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('stock_batches')->nullOnDelete();
            $table->unsignedInteger('quantity_base');
            $table->unsignedInteger('unit_cost_minor');
            $table->date('expires_on')->nullable();
        });

        Schema::create('supplier_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('supplier_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('amount_minor');
            $table->string('method', 32);
            $table->string('reference', 64)->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('paid_on');
            $table->timestamps();
        });

        Schema::create('expense_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('slug');
            $table->unique(['restaurant_id', 'slug']);
            $table->timestamps();
        });

        Schema::create('expenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('category_id')->constrained('expense_categories')->restrictOnDelete();
            $table->string('description');
            $table->unsignedInteger('amount_minor');
            $table->string('status', 24)->default('draft');
            $table->date('spent_on');
            $table->boolean('recurring')->default(false);
            $table->string('attachment_path')->nullable();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamps();
        });

        Schema::create('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->uuid('public_id')->unique();
            $table->string('name');
            $table->string('phone', 32)->nullable();
            $table->string('email')->nullable();
            $table->date('birthday')->nullable();
            $table->string('segment', 24)->default('regular');
            $table->text('notes')->nullable();
            $table->softDeletes();
            $table->timestamps();
            $table->index(['restaurant_id', 'phone']);
        });

        Schema::create('customer_addresses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('label', 32)->default('home');
            $table->string('line');
            $table->string('area')->nullable();
            $table->string('postal_code', 16)->nullable();
            $table->timestamps();
        });

        Schema::create('customer_consents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('purpose', 64);
            $table->boolean('granted');
            $table->timestamp('recorded_at');
            $table->string('source', 32)->default('staff');
        });

        Schema::create('loyalty_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->integer('points_balance')->default(0);
            $table->string('tier', 24)->default('member');
            $table->timestamps();
            $table->unique('customer_id');
        });

        Schema::create('loyalty_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('loyalty_account_id')->constrained()->cascadeOnDelete();
            $table->integer('points');
            $table->string('reason', 32);
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();
        });

        Schema::create('promotions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('code', 32)->nullable();
            $table->string('type', 24);
            $table->unsignedInteger('value')->default(0);
            $table->unsignedInteger('max_discount_minor')->nullable();
            $table->unsignedInteger('min_subtotal_minor')->default(0);
            $table->boolean('auto_apply')->default(false);
            $table->boolean('stackable')->default(false);
            $table->boolean('is_active')->default(true);
            $table->json('product_ids')->nullable();
            $table->json('category_ids')->nullable();
            $table->json('branch_ids')->nullable();
            $table->unsignedInteger('usage_limit')->nullable();
            $table->unsignedInteger('used_count')->default(0);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->time('daily_start')->nullable();
            $table->time('daily_end')->nullable();
            $table->timestamps();
            $table->unique(['restaurant_id', 'code']);
        });

        Schema::create('gift_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('code_hash', 64)->unique();
            $table->string('code_hint', 8);
            $table->unsignedInteger('initial_minor');
            $table->unsignedInteger('balance_minor');
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('delivery_zones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->json('areas');
            $table->unsignedInteger('fee_minor')->default(0);
            $table->unsignedInteger('min_order_minor')->default(0);
            $table->unsignedSmallInteger('eta_minutes')->default(45);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('number_sequences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('series', 24);
            $table->unsignedInteger('current')->default(0);
            $table->unique(['branch_id', 'series']);
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->uuid('public_id')->unique();
            $table->string('number', 32);
            $table->string('channel', 24);
            $table->string('status', 24)->default('confirmed');
            $table->foreignId('dining_table_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('table_session_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('session_device_id')->nullable();
            $table->unsignedSmallInteger('guest_count')->default(1);
            $table->text('note')->nullable();
            $table->unsignedInteger('subtotal_minor')->default(0);
            $table->unsignedInteger('discount_minor')->default(0);
            $table->unsignedInteger('service_minor')->default(0);
            $table->unsignedInteger('tax_minor')->default(0);
            $table->unsignedInteger('total_minor')->default(0);
            $table->unsignedInteger('tax_bps')->default(0);
            $table->unsignedInteger('secondary_tax_bps')->default(0);
            $table->unsignedInteger('service_bps')->default(0);
            $table->boolean('prices_include_tax')->default(true);
            $table->foreignId('promotion_id')->nullable()->constrained()->nullOnDelete();
            $table->string('coupon_code', 32)->nullable();
            $table->string('idempotency_key', 80)->nullable();
            $table->string('priority', 16)->default('normal');
            $table->timestamp('scheduled_for')->nullable();
            $table->string('delivery_area')->nullable();
            $table->unsignedInteger('delivery_fee_minor')->default(0);
            $table->string('pickup_token', 16)->nullable();
            $table->foreignId('assignee_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('placed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('waiter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['branch_id', 'number']);
            $table->index(['restaurant_id', 'status', 'created_at']);
            $table->index(['table_session_id', 'status']);
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('variation_id')->nullable()->constrained('product_variations')->nullOnDelete();
            $table->foreignId('recipe_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('recipe_version')->nullable();
            $table->string('name_snapshot');
            $table->unsignedInteger('qty');
            $table->unsignedInteger('unit_price_minor');
            $table->integer('modifiers_total_minor')->default(0);
            $table->unsignedInteger('line_total_minor');
            $table->text('note')->nullable();
            $table->string('status', 24)->default('pending');
            $table->foreignId('station_id')->nullable()->constrained('kitchen_stations')->nullOnDelete();
            $table->unsignedSmallInteger('prep_minutes')->default(15);
            $table->string('course', 16)->default('now');
            $table->timestamp('deducted_at')->nullable();
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('order_item_modifiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('modifier_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name_snapshot');
            $table->integer('price_delta_minor')->default(0);
            $table->foreignId('ingredient_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('ingredient_qty_base')->default(0);
        });

        Schema::create('order_status_histories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->string('from_status', 24)->nullable();
            $table->string('to_status', 24);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        Schema::create('kitchen_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('station_id')->constrained('kitchen_stations')->restrictOnDelete();
            $table->string('status', 24)->default('new');
            $table->timestamp('warned_at')->nullable();
            $table->timestamps();
            $table->unique(['order_id', 'station_id']);
        });

        Schema::create('kitchen_ticket_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kitchen_ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_item_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('order_id')->nullable()->constrained()->restrictOnDelete();
            $table->uuid('public_id')->unique();
            $table->string('number', 32);
            $table->string('status', 16)->default('open');
            $table->string('party_label', 64)->nullable();
            $table->unsignedInteger('subtotal_minor')->default(0);
            $table->unsignedInteger('discount_minor')->default(0);
            $table->unsignedInteger('service_minor')->default(0);
            $table->unsignedInteger('tax_minor')->default(0);
            $table->unsignedInteger('delivery_fee_minor')->default(0);
            $table->unsignedInteger('total_minor')->default(0);
            $table->unsignedInteger('paid_minor')->default(0);
            $table->boolean('prices_include_tax')->default(true);
            $table->unsignedInteger('tax_bps')->default(0);
            $table->json('snapshot')->nullable();
            $table->timestamp('finalized_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['branch_id', 'number']);
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('order_item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('description');
            $table->unsignedInteger('qty');
            $table->unsignedInteger('unit_price_minor');
            $table->unsignedInteger('line_total_minor');
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->constrained()->restrictOnDelete();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('cash_session_id')->nullable()->index();
            $table->string('method', 24);
            $table->string('status', 32)->default('pending_verification');
            $table->unsignedInteger('amount_minor');
            $table->unsignedInteger('tendered_minor')->nullable();
            $table->unsignedInteger('change_minor')->default(0);
            $table->string('reference', 80)->nullable();
            $table->foreignId('gift_card_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->string('idempotency_key', 80)->nullable();
            $table->timestamps();
            $table->index(['invoice_id', 'status']);
            $table->unique(['restaurant_id', 'idempotency_key']);
        });

        Schema::create('refunds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('payment_id')->constrained()->restrictOnDelete();
            $table->foreignId('invoice_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('amount_minor');
            $table->string('reason');
            $table->boolean('food_prepared')->default(true);
            $table->boolean('restore_stock')->default(false);
            $table->string('status', 24)->default('posted');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->restrictOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('invoice_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('refund_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('expense_id')->nullable()->constrained()->nullOnDelete();
            $table->string('account', 32);
            $table->string('direction', 8);
            $table->unsignedInteger('amount_minor');
            $table->string('memo')->nullable();
            $table->timestamps();
            $table->index(['invoice_id', 'account']);
        });

        Schema::create('cash_registers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('cash_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cash_register_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('status', 16)->default('open');
            $table->unsignedInteger('opening_minor');
            $table->unsignedInteger('expected_minor')->nullable();
            $table->unsignedInteger('actual_minor')->nullable();
            $table->integer('variance_minor')->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cash_session_id')->constrained()->cascadeOnDelete();
            $table->string('type', 32);
            $table->integer('amount_minor');
            $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('expense_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('waiting_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->uuid('public_id')->unique();
            $table->string('queue_number', 16);
            $table->string('guest_name');
            $table->string('phone', 32)->nullable();
            $table->unsignedSmallInteger('adults')->default(1);
            $table->unsignedSmallInteger('children')->default(0);
            $table->string('preference', 64)->nullable();
            $table->unsignedSmallInteger('estimated_minutes')->nullable();
            $table->string('status', 24)->default('waiting');
            $table->foreignId('dining_table_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('seated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dining_table_id')->nullable()->constrained()->nullOnDelete();
            $table->string('guest_name');
            $table->string('phone', 32)->nullable();
            $table->unsignedSmallInteger('party_size');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('status', 24)->default('booked');
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['dining_table_id', 'starts_at']);
        });

        Schema::create('service_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dining_table_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('table_session_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 32);
            $table->string('status', 16)->default('open');
            $table->text('note')->nullable();
            $table->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('completed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('escalated_at')->nullable();
            $table->timestamps();
        });

        Schema::create('feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('table_session_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('overall')->nullable();
            $table->unsignedTinyInteger('food')->nullable();
            $table->unsignedTinyInteger('taste')->nullable();
            $table->unsignedTinyInteger('temperature')->nullable();
            $table->unsignedTinyInteger('staff')->nullable();
            $table->unsignedTinyInteger('speed')->nullable();
            $table->unsignedTinyInteger('cleanliness')->nullable();
            $table->unsignedTinyInteger('value')->nullable();
            $table->text('comments')->nullable();
            $table->string('complaint_category', 64)->nullable();
            $table->boolean('anonymous')->default(true);
            $table->string('contact')->nullable();
            $table->string('follow_up_status', 24)->default('none');
            $table->text('follow_up_notes')->nullable();
            $table->timestamps();
        });

        Schema::create('activity_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('audience', 32)->default('staff');
            $table->string('role_slug', 64)->nullable();
            $table->string('type', 48);
            $table->string('severity', 16)->default('info');
            $table->string('title');
            $table->text('body')->nullable();
            $table->json('data')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('acknowledged_at')->nullable();
            $table->timestamps();
            $table->index(['restaurant_id', 'created_at']);
        });

        Schema::create('printers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('station_id')->nullable()->constrained('kitchen_stations')->nullOnDelete();
            $table->string('name');
            $table->string('kind', 24)->default('network');
            $table->string('host')->nullable();
            $table->unsignedSmallInteger('port')->default(9100);
            $table->unsignedSmallInteger('paper_mm')->default(80);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('print_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('printer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 24);
            $table->string('status', 16)->default('queued');
            $table->string('dedupe_key', 80)->nullable();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('printed_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'printer_id']);
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 64);
            $table->string('subject_type', 64)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('context')->nullable();
            $table->string('ip', 45)->nullable();
            $table->timestamp('created_at')->useCurrent();
            $table->index(['restaurant_id', 'created_at']);
        });

        Schema::create('ai_request_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider', 24);
            $table->string('purpose', 32);
            $table->string('status', 16);
            $table->unsignedInteger('latency_ms')->nullable();
            $table->unsignedInteger('tokens_in')->nullable();
            $table->unsignedInteger('tokens_out')->nullable();
            $table->string('error')->nullable();
            $table->timestamps();
        });

        Schema::create('outbox_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('sequence');
            $table->string('type', 64);
            $table->json('payload');
            $table->string('status', 16)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->text('last_error')->nullable();
            $table->timestamp('available_at')->nullable();
            $table->timestamps();
            $table->unique(['restaurant_id', 'sequence']);
            $table->index(['status', 'available_at']);
        });

        Schema::create('idempotency_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('key', 80);
            $table->string('request_hash', 64);
            $table->string('resource_type', 48)->nullable();
            $table->unsignedBigInteger('resource_id')->nullable();
            $table->json('response')->nullable();
            $table->timestamps();
            $table->unique(['restaurant_id', 'key']);
        });

        Schema::create('announcements', function (Blueprint $table) {
            $table->id();
            $table->string('title');
            $table->text('body');
            $table->string('severity', 16)->default('info');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('support_tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('subject');
            $table->text('body');
            $table->string('status', 24)->default('open');
            $table->string('priority', 16)->default('normal');
            $table->timestamps();
        });

        Schema::create('ticket_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('support_ticket_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->text('body');
            $table->timestamps();
        });

        Schema::create('backup_records', function (Blueprint $table) {
            $table->id();
            $table->string('disk', 32)->default('local');
            $table->string('path');
            $table->unsignedBigInteger('bytes')->default(0);
            $table->string('checksum', 64)->nullable();
            $table->boolean('encrypted')->default(false);
            $table->string('status', 16)->default('completed');
            $table->text('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('work_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('role_name')->nullable();
            $table->timestamps();
        });

        Schema::create('attendance_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16)->default('work');
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
        });

        Schema::create('sync_cursors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('stream', 32);
            $table->unsignedBigInteger('last_sequence')->default(0);
            $table->timestamp('synced_at')->nullable();
            $table->unique(['restaurant_id', 'branch_id', 'stream']);
        });

        Schema::create('qr_scans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dining_table_id')->constrained()->cascadeOnDelete();
            $table->timestamp('scanned_at')->useCurrent();
            $table->string('agent_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        $tables = [
            'qr_scans', 'sync_cursors', 'attendance_records', 'work_shifts', 'backup_records',
            'ticket_messages', 'support_tickets', 'announcements', 'idempotency_records', 'outbox_events',
            'ai_request_logs', 'audit_logs', 'print_jobs', 'printers', 'activity_notifications', 'feedback',
            'service_requests', 'reservations', 'waiting_entries', 'cash_movements', 'payments', 'cash_sessions',
            'cash_registers', 'ledger_entries', 'refunds', 'invoice_lines', 'invoices', 'kitchen_ticket_items',
            'kitchen_tickets', 'order_status_histories', 'order_item_modifiers', 'order_items', 'orders',
            'number_sequences', 'delivery_zones', 'gift_cards', 'promotions', 'loyalty_transactions',
            'loyalty_accounts', 'customer_consents', 'customer_addresses', 'customers', 'expenses',
            'expense_categories', 'supplier_payments', 'goods_receipt_items', 'goods_receipts',
            'purchase_order_items', 'purchase_orders', 'suppliers',
        ];
        foreach ($tables as $table) {
            Schema::dropIfExists($table);
        }
    }
};
