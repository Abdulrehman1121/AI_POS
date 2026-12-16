<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->unsignedInteger('branch_limit')->default(1);
            $table->unsignedInteger('staff_limit')->default(10);
            $table->unsignedInteger('price_minor')->default(0);
            $table->unsignedInteger('trial_days')->default(14);
            $table->unsignedInteger('grace_days')->default(14);
            $table->json('modules');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('restaurants', function (Blueprint $table) {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->string('name');
            $table->string('slug')->unique();
            $table->string('legal_name')->nullable();
            $table->string('ntn', 32)->nullable();
            $table->string('tax_registration', 64)->nullable();
            $table->string('phone', 32)->nullable();
            $table->string('email')->nullable();
            $table->string('currency', 3)->default('PKR');
            $table->string('timezone')->default('Asia/Karachi');
            $table->json('languages')->nullable();
            $table->string('logo_path')->nullable();
            $table->string('accent_color', 7)->default('#F04A22');
            $table->string('status', 24)->default('active');
            $table->boolean('is_demo')->default(false);
            $table->foreignId('plan_id')->nullable()->constrained('subscription_plans')->nullOnDelete();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('subscription_ends_at')->nullable();
            $table->timestamp('grace_ends_at')->nullable();
            $table->json('onboarding')->nullable();
            $table->json('branding')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        Schema::create('branches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->uuid('public_id')->unique();
            $table->string('name');
            $table->string('code', 16);
            $table->string('phone', 32)->nullable();
            $table->string('address')->nullable();
            $table->string('city')->nullable();
            $table->string('registration_no', 64)->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('accepts_remote_orders')->default(true);
            $table->json('hours')->nullable();
            $table->unique(['restaurant_id', 'code']);
            $table->timestamps();
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('slug')->unique();
            $table->boolean('is_system')->default(false);
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('group', 64);
            $table->string('description');
            $table->timestamps();
        });

        Schema::create('permission_role', function (Blueprint $table) {
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->foreignId('permission_id')->constrained()->cascadeOnDelete();
            $table->primary(['role_id', 'permission_id']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('restaurant_id')->nullable()->after('id')->constrained()->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->after('restaurant_id')->constrained()->nullOnDelete();
            $table->foreignId('role_id')->nullable()->after('branch_id')->constrained()->nullOnDelete();
            $table->uuid('public_id')->nullable()->unique()->after('role_id');
            $table->string('staff_code', 16)->nullable()->after('public_id');
            $table->string('phone', 32)->nullable();
            $table->string('locale', 12)->default('en');
            $table->string('pin_hash')->nullable();
            $table->text('two_factor_secret')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->text('recovery_codes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('failed_login_attempts')->default(0);
            $table->timestamp('locked_until')->nullable();
            $table->timestamp('last_login_at')->nullable();
            $table->softDeletes();
            $table->unique(['restaurant_id', 'staff_code']);
        });

        Schema::create('restaurant_subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('subscription_plans')->restrictOnDelete();
            $table->string('status', 24)->default('trial');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('grace_ends_at')->nullable();
            $table->timestamps();
        });

        Schema::create('subscription_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained('restaurant_subscriptions')->nullOnDelete();
            $table->unsignedInteger('amount_minor');
            $table->string('method', 32);
            $table->string('reference', 64)->nullable();
            $table->timestamp('paid_on');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('notes')->nullable();
            $table->timestamps();
        });

        Schema::create('licenses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('key_hash', 64)->unique();
            $table->string('label');
            $table->unsignedInteger('max_branches')->default(1);
            $table->date('expires_on')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->string('version', 32)->nullable();
            $table->timestamps();
        });

        Schema::create('feature_flags', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('scope', 32)->default('platform');
            $table->string('key');
            $table->boolean('enabled')->default(false);
            $table->json('payload')->nullable();
            $table->timestamps();
            $table->unique(['scope', 'key']);
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('scope', 32);
            $table->string('key');
            $table->json('value')->nullable();
            $table->boolean('is_secret')->default(false);
            $table->timestamps();
            $table->unique(['scope', 'key']);
        });

        Schema::create('floors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('area_type', 24)->default('indoor');
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
        });

        Schema::create('kitchen_stations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('code', 32);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort')->default(0);
            $table->timestamps();
            $table->unique(['branch_id', 'code']);
        });

        Schema::create('dining_tables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('floor_id')->constrained()->cascadeOnDelete();
            $table->string('public_id', 64)->unique();
            $table->string('name');
            $table->string('number', 16);
            $table->unsignedSmallInteger('capacity')->default(4);
            $table->string('shape', 16)->default('rect');
            $table->integer('pos_x')->default(40);
            $table->integer('pos_y')->default(40);
            $table->unsignedInteger('width')->default(96);
            $table->unsignedInteger('height')->default(96);
            $table->foreignId('assigned_waiter_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('occupancy', 24)->default('available');
            $table->string('order_state', 24)->default('none');
            $table->string('payment_state', 24)->default('none');
            $table->boolean('qr_revoked')->default(false);
            $table->timestamps();
            $table->unique(['branch_id', 'number']);
        });

        Schema::create('table_sessions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dining_table_id')->constrained()->cascadeOnDelete();
            $table->uuid('public_id')->unique();
            $table->string('status', 16)->default('open');
            $table->string('pin_hash')->nullable();
            $table->unsignedSmallInteger('pin_attempts')->default(0);
            $table->timestamp('pin_locked_until')->nullable();
            $table->unsignedSmallInteger('guest_count')->default(1);
            $table->unsignedSmallInteger('adults')->default(1);
            $table->unsignedSmallInteger('children')->default(0);
            $table->foreignId('opened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('opened_at');
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();
            $table->index(['dining_table_id', 'status']);
        });

        Schema::create('session_devices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('table_session_id')->constrained()->cascadeOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('label', 64)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('join_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('dining_table_id')->constrained()->cascadeOnDelete();
            $table->string('secret_hash', 64)->unique();
            $table->string('status', 16)->default('pending');
            $table->text('issued_token')->nullable();
            $table->foreignId('session_device_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('expires_at');
            $table->timestamps();
        });

        Schema::create('units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('code', 16);
            $table->string('name');
            $table->string('dimension', 16);
            $table->unsignedBigInteger('to_base_micro');
            $table->timestamps();
            $table->unique(['restaurant_id', 'code']);
        });

        Schema::create('ingredients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('sku', 32)->nullable();
            $table->foreignId('unit_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('cost_per_base_minor')->default(0);
            $table->unsignedInteger('reorder_level')->default(0);
            $table->boolean('is_allergen')->default(false);
            $table->timestamps();
        });

        Schema::create('menu_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('parent_id')->nullable()->constrained('menu_categories')->nullOnDelete();
            $table->string('name');
            $table->string('name_ur')->nullable();
            $table->string('name_ur_rom')->nullable();
            $table->string('slug');
            $table->string('service_role', 24)->default('other');
            $table->unsignedInteger('sort')->default(0);
            $table->time('available_from')->nullable();
            $table->time('available_until')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['restaurant_id', 'slug']);
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained('menu_categories')->nullOnDelete();
            $table->foreignId('station_id')->nullable()->constrained('kitchen_stations')->nullOnDelete();
            $table->uuid('public_id')->unique();
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->string('sku', 32)->nullable();
            $table->string('barcode', 64)->nullable();
            $table->unsignedInteger('price_minor');
            $table->unsignedInteger('cost_minor')->default(0);
            $table->unsignedSmallInteger('prep_minutes')->default(15);
            $table->unsignedTinyInteger('spice_level')->default(1);
            $table->string('cuisine', 32)->default('desi');
            $table->string('diet', 24)->default('omnivore');
            $table->string('serving_label')->nullable();
            $table->unsignedTinyInteger('serves')->default(1);
            $table->unsignedInteger('calories')->nullable();
            $table->json('allergens')->nullable();
            $table->text('ingredients_text')->nullable();
            $table->string('image_path')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_featured')->default(false);
            $table->boolean('is_new')->default(false);
            $table->boolean('sold_out')->default(false);
            $table->boolean('is_combo')->default(false);
            $table->unsignedInteger('sort')->default(0);
            $table->unsignedInteger('popularity')->default(0);
            $table->softDeletes();
            $table->timestamps();
            $table->unique(['restaurant_id', 'slug']);
            $table->index(['restaurant_id', 'is_active']);
        });

        Schema::create('product_translations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('locale', 12);
            $table->string('name');
            $table->text('description')->nullable();
            $table->unique(['product_id', 'locale']);
        });

        Schema::create('product_branch_prices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('price_minor')->nullable();
            $table->boolean('is_available')->default(true);
            $table->unique(['product_id', 'branch_id']);
        });

        Schema::create('product_variations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->integer('price_delta_minor')->default(0);
            $table->boolean('is_default')->default(false);
            $table->unsignedInteger('sort')->default(0);
        });

        Schema::create('modifier_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('selection', 16)->default('optional');
            $table->unsignedTinyInteger('min_select')->default(0);
            $table->unsignedTinyInteger('max_select')->default(1);
            $table->timestamps();
        });

        Schema::create('modifiers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('modifier_group_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->integer('price_delta_minor')->default(0);
            $table->foreignId('ingredient_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedInteger('ingredient_qty_base')->default(0);
            $table->unsignedInteger('sort')->default(0);
        });

        Schema::create('modifier_group_product', function (Blueprint $table) {
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('modifier_group_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('sort')->default(0);
            $table->primary(['product_id', 'modifier_group_id']);
        });

        Schema::create('recipes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('version')->default(1);
            $table->unsignedInteger('yield_bps')->default(10000);
            $table->boolean('is_current')->default(true);
            $table->timestamps();
        });

        Schema::create('recipe_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recipe_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity_base');
            $table->string('note')->nullable();
        });

        Schema::create('inventory_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->boolean('is_default')->default(false);
            $table->timestamps();
        });

        Schema::create('inventory_balances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained('inventory_locations')->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->cascadeOnDelete();
            $table->bigInteger('quantity_base')->default(0);
            $table->timestamps();
            $table->unique(['location_id', 'ingredient_id']);
        });

        Schema::create('stock_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('location_id')->constrained('inventory_locations')->cascadeOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('quantity_received');
            $table->unsignedInteger('quantity_remaining');
            $table->unsignedInteger('unit_cost_minor')->default(0);
            $table->date('expires_on')->nullable();
            $table->timestamp('received_at');
            $table->string('source', 32)->default('opening');
            $table->timestamps();
            $table->index(['ingredient_id', 'expires_on']);
        });

        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('restaurant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('location_id')->constrained('inventory_locations')->restrictOnDelete();
            $table->foreignId('ingredient_id')->constrained()->restrictOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('stock_batches')->nullOnDelete();
            $table->bigInteger('quantity_base');
            $table->string('kind', 32);
            $table->string('reference_type', 48)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('dedupe_key', 80)->nullable();
            $table->string('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['dedupe_key']);
            $table->index(['reference_type', 'reference_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inventory_movements');
        Schema::dropIfExists('stock_batches');
        Schema::dropIfExists('inventory_balances');
        Schema::dropIfExists('inventory_locations');
        Schema::dropIfExists('recipe_items');
        Schema::dropIfExists('recipes');
        Schema::dropIfExists('modifier_group_product');
        Schema::dropIfExists('modifiers');
        Schema::dropIfExists('modifier_groups');
        Schema::dropIfExists('product_variations');
        Schema::dropIfExists('product_branch_prices');
        Schema::dropIfExists('product_translations');
        Schema::dropIfExists('products');
        Schema::dropIfExists('menu_categories');
        Schema::dropIfExists('ingredients');
        Schema::dropIfExists('units');
        Schema::dropIfExists('join_requests');
        Schema::dropIfExists('session_devices');
        Schema::dropIfExists('table_sessions');
        Schema::dropIfExists('dining_tables');
        Schema::dropIfExists('kitchen_stations');
        Schema::dropIfExists('floors');
        Schema::dropIfExists('settings');
        Schema::dropIfExists('feature_flags');
        Schema::dropIfExists('licenses');
        Schema::dropIfExists('subscription_payments');
        Schema::dropIfExists('restaurant_subscriptions');
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['restaurant_id', 'staff_code']);
            $table->dropConstrainedForeignId('role_id');
            $table->dropConstrainedForeignId('branch_id');
            $table->dropConstrainedForeignId('restaurant_id');
        });
        Schema::dropIfExists('permission_role');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('roles');
        Schema::dropIfExists('branches');
        Schema::dropIfExists('restaurants');
        Schema::dropIfExists('subscription_plans');
    }
};
