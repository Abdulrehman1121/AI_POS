<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Restaurant;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedJsonResponse;

final class RestaurantExport
{
    private const DATASETS = [
        'branches' => 'id public_id name code city is_active',
        'menu_categories' => 'id parent_id name name_ur name_ur_rom slug service_role sort available_from available_until is_active',
        'products' => 'id public_id category_id station_id name slug description sku price_minor serves is_active sold_out deleted_at',
        'kitchen_stations' => 'id branch_id name code is_active',
        'ingredients' => 'id name sku unit_id reorder_level',
        'inventory_locations' => 'id branch_id name is_default',
        'inventory_balances' => 'id location_id ingredient_id quantity_base',
        'stock_batches' => 'id location_id ingredient_id quantity_received quantity_remaining unit_cost_minor expires_on received_at source',
        'inventory_movements' => 'id branch_id location_id ingredient_id batch_id quantity_base kind reference_type reference_id cost_minor lot_allocations created_at',
        'suppliers' => 'id name is_active',
        'purchase_orders' => 'id branch_id supplier_id number status total_minor approved_at created_at',
        'goods_receipts' => 'id branch_id purchase_order_id location_id number received_at',
        'supplier_payments' => 'id supplier_id purchase_order_id amount_minor method paid_on',
        'customers' => 'id public_id name email phone birthday segment created_at',
        'loyalty_accounts' => 'id customer_id points_balance tier',
        'loyalty_transactions' => 'id loyalty_account_id points reason reference_id created_at',
        'orders' => 'id public_id branch_id customer_id number channel status subtotal_minor discount_minor service_minor tax_minor delivery_fee_minor total_minor created_at',
        'order_items' => 'id order_id product_id variation_id name_snapshot qty unit_price_minor modifiers_total_minor line_total_minor status station_id',
        'invoices' => 'id public_id branch_id order_id number status subtotal_minor discount_minor service_minor tax_minor delivery_fee_minor total_minor paid_minor finalized_at created_at',
        'payments' => 'id branch_id invoice_id method status amount_minor verified_at created_at',
        'refunds' => 'id payment_id invoice_id amount_minor status created_at',
        'expense_categories' => 'id name slug',
        'expenses' => 'id branch_id category_id description amount_minor status spent_on approved_at',
        'ledger_entries' => 'id branch_id invoice_id payment_id refund_id expense_id account direction amount_minor created_at',
    ];

    private const RELATED_DATASETS = [
        'product_variations' => ['products', 'product_id', 'id product_id name price_delta_minor is_default is_active sort'],
        'product_branch_prices' => ['products', 'product_id', 'id product_id branch_id station_id price_minor is_available'],
        'purchase_order_items' => ['purchase_orders', 'purchase_order_id', 'id purchase_order_id ingredient_id quantity_base unit_cost_minor line_total_minor'],
        'goods_receipt_items' => ['goods_receipts', 'goods_receipt_id', 'id goods_receipt_id ingredient_id batch_id quantity_base unit_cost_minor expires_on'],
        'customer_addresses' => ['customers', 'customer_id', 'id customer_id label line area postal_code'],
        'customer_consents' => ['customers', 'customer_id', 'id customer_id purpose granted recorded_at source'],
        'order_item_modifiers' => ['order_items', 'order_item_id', 'id order_item_id modifier_id name_snapshot price_delta_minor'],
        'invoice_lines' => ['invoices', 'invoice_id', 'id invoice_id order_item_id description qty unit_price_minor line_total_minor'],
    ];

    public function download(Restaurant $restaurant): StreamedJsonResponse
    {
        $id = (int) $restaurant->id;
        $activeCustomers = DB::table('customers')->where('restaurant_id', $id)->whereNull('deleted_at');
        $activeAccounts = DB::table('loyalty_accounts')->where('restaurant_id', $id)
            ->whereIn('customer_id', (clone $activeCustomers)->select('id'));
        $data = [];
        foreach (self::DATASETS as $table => $fields) {
            $query = match ($table) {
                'customers' => clone $activeCustomers,
                'loyalty_accounts' => clone $activeAccounts,
                'loyalty_transactions' => DB::table($table)->where('restaurant_id', $id)
                    ->whereIn('loyalty_account_id', (clone $activeAccounts)->select('id')),
                default => DB::table($table)->where('restaurant_id', $id),
            };
            $data[$table] = $query->select(explode(' ', $fields))->lazyById(500);
        }
        foreach (self::RELATED_DATASETS as $table => [$parent, $foreignKey, $fields]) {
            $owner = $parent === 'customers' ? clone $activeCustomers : DB::table($parent)->where('restaurant_id', $id);
            $data[$table] = DB::table($table)->whereIn($foreignKey, $owner->select('id'))
                ->select(explode(' ', $fields))->lazyById(500);
        }

        $response = response()->streamJson([
            'schema_version' => 1,
            'exported_at' => now()->toIso8601String(),
            'restaurant' => $restaurant->only(['name', 'currency', 'timezone']),
            'records' => $data,
        ], headers: [
            'Content-Disposition' => 'attachment; filename="restaurant-data.json"',
            'Cache-Control' => 'private, no-store',
        ]);
        $emit = $response->getCallback();

        return $response->setCallback(fn () => DB::transaction($emit));
    }
}
