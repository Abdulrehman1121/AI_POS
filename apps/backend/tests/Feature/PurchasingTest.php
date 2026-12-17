<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Ingredient;
use App\Models\InventoryLocation;
use Database\Seeders\RestaurantDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PurchasingTest extends TestCase
{
    use RefreshDatabase;

    private function loginOwner(): void
    {
        putenv('RESTAURANT_DEMO_PASSWORD=local-validation-only');
        $this->seed(RestaurantDemoSeeder::class);
        $token = $this->postJson('/api/login', ['email' => 'owner1@demo.test', 'password' => 'local-validation-only'])->assertOk()->json('token');
        $this->withToken($token);
    }

    public function test_receiving_an_approved_purchase_adds_stock_once(): void
    {
        $this->loginOwner();
        $ingredient = Ingredient::query()->where('sku', 'DEMO-CHICKEN')->firstOrFail();
        $location = InventoryLocation::query()->where('restaurant_id', $ingredient->restaurant_id)->firstOrFail();
        $supplier = $this->postJson('/api/staff/suppliers', ['name' => 'Test poultry supplier'])->assertSuccessful()->json('id');
        $payload = [
            'supplier_id' => $supplier,
            'idempotency_key' => (string) Str::uuid(),
            'lines' => [['ingredient_id' => $ingredient->id, 'quantity_base' => 10, 'unit_cost_minor' => 80]],
        ];
        $order = $this->postJson('/api/staff/purchases', $payload)->assertSuccessful()->assertJsonPath('total_minor', 800)->json('id');
        $this->postJson('/api/staff/purchases', $payload)->assertSuccessful()->assertJsonPath('id', $order);
        $receive = '/api/staff/purchases/'.$order.'/receive';
        $details = ['location_id' => $location->id, 'expires_on' => '2027-01-31'];
        $this->postJson($receive, $details)->assertUnprocessable();
        $this->postJson('/api/staff/purchases/'.$order.'/approve')->assertOk()->assertJsonPath('status', 'approved');
        $receipt = $this->postJson($receive, $details)->assertSuccessful()->json('id');
        $this->postJson($receive, $details)->assertSuccessful()->assertJsonPath('id', $receipt);
        $this->postJson($receive, array_replace($details, ['expires_on' => '2027-02-01']))->assertConflict();

        $this->assertDatabaseCount('goods_receipts', 1);
        $this->assertDatabaseHas('inventory_balances', ['ingredient_id' => $ingredient->id, 'quantity_base' => 100010]);
        $this->assertDatabaseHas('stock_batches', ['ingredient_id' => $ingredient->id, 'quantity_remaining' => 10, 'unit_cost_minor' => 80]);
    }

    public function test_partial_receipts_are_idempotent_and_cannot_over_receive(): void
    {
        $this->loginOwner();
        $ingredient = Ingredient::query()->where('sku', 'DEMO-CHICKEN')->firstOrFail();
        $location = InventoryLocation::query()->where('restaurant_id', $ingredient->restaurant_id)->firstOrFail();
        $otherBranch = Branch::query()->where('restaurant_id', '!=', $ingredient->restaurant_id)->firstOrFail();
        $otherLocation = InventoryLocation::query()->create([
            'restaurant_id' => $otherBranch->restaurant_id, 'branch_id' => $otherBranch->id, 'name' => 'Other branch store',
        ]);
        $supplier = $this->postJson('/api/staff/suppliers', ['name' => 'Partial shipment supplier'])->assertSuccessful()->json('id');
        $order = $this->postJson('/api/staff/purchases', [
            'supplier_id' => $supplier, 'idempotency_key' => (string) Str::uuid(),
            'lines' => [['ingredient_id' => $ingredient->id, 'quantity_base' => 10, 'unit_cost_minor' => 80]],
        ])->assertSuccessful()->json('id');
        $endpoint = '/api/staff/purchases/'.$order;
        $this->postJson($endpoint.'/approve')->assertOk();
        $details = [
            'location_id' => $location->id, 'idempotency_key' => (string) Str::uuid(),
            'lines' => [['ingredient_id' => $ingredient->id, 'quantity_base' => 4]],
        ];
        $receive = $endpoint.'/receive';
        $this->postJson($receive, array_replace($details, ['location_id' => $otherLocation->id]))->assertNotFound();
        $receipt = $this->postJson($receive, $details)->assertCreated()->json('id');
        $this->postJson($receive, $details)->assertOk()->assertJsonPath('id', $receipt);
        $this->postJson($receive, array_replace($details, ['expires_on' => '2027-03-01']))->assertConflict();
        $this->getJson('/api/staff/purchases')->assertOk()
            ->assertJsonPath('orders.0.status', 'partially_received')
            ->assertJsonPath('orders.0.items.0.received_quantity', 4);
        $this->assertDatabaseHas('inventory_balances', ['ingredient_id' => $ingredient->id, 'quantity_base' => 100004]);

        $details['idempotency_key'] = (string) Str::uuid();
        $details['lines'][0]['quantity_base'] = 7;
        $this->postJson($receive, $details)->assertUnprocessable();
        $details['lines'][0]['quantity_base'] = 6;
        $this->postJson($receive, $details)->assertCreated();
        $this->assertDatabaseHas('purchase_orders', ['id' => $order, 'status' => 'received']);
        $this->assertDatabaseHas('inventory_balances', ['ingredient_id' => $ingredient->id, 'quantity_base' => 100010]);
        $this->assertDatabaseCount('goods_receipts', 2);
    }

    public function test_supplier_payments_are_scoped_to_received_value_and_do_not_touch_cash_drawers(): void
    {
        $this->loginOwner();
        $ingredient = Ingredient::query()->where('sku', 'DEMO-CHICKEN')->firstOrFail();
        $location = InventoryLocation::query()->where('restaurant_id', $ingredient->restaurant_id)->firstOrFail();
        $supplier = $this->postJson('/api/staff/suppliers', ['name' => 'Supplier with an invoice'])->assertSuccessful()->json('id');
        $order = $this->postJson('/api/staff/purchases', [
            'supplier_id' => $supplier, 'idempotency_key' => (string) Str::uuid(),
            'lines' => [['ingredient_id' => $ingredient->id, 'quantity_base' => 10, 'unit_cost_minor' => 80]],
        ])->assertSuccessful()->json('id');
        $endpoint = '/api/staff/purchases/'.$order;
        $request = [
            'amount_minor' => 100, 'method' => 'raast', 'reference' => 'BANK-123',
            'paid_on' => now('Asia/Karachi')->toDateString(), 'idempotency_key' => (string) Str::uuid(),
        ];
        $this->postJson($endpoint.'/payments', $request)->assertUnprocessable();
        $this->postJson($endpoint.'/approve')->assertSuccessful();
        $this->postJson($endpoint.'/receive', [
            'location_id' => $location->id, 'idempotency_key' => (string) Str::uuid(),
            'lines' => [['ingredient_id' => $ingredient->id, 'quantity_base' => 4]],
        ])->assertCreated();
        $payment = $this->postJson($endpoint.'/payments', $request)->assertCreated()->json('id');
        $this->postJson($endpoint.'/payments', $request)->assertOk()->assertJsonPath('id', $payment);
        $this->postJson($endpoint.'/payments', array_replace($request, ['amount_minor' => 101]))->assertConflict();
        $this->postJson($endpoint.'/payments', array_replace($request, ['amount_minor' => 221, 'idempotency_key' => (string) Str::uuid()]))
            ->assertUnprocessable();
        $this->getJson('/api/staff/purchases')->assertOk()->assertJsonPath('orders.0.paid_minor', 100);
        $this->assertDatabaseCount('supplier_payments', 1);
        $this->assertDatabaseCount('cash_movements', 0);
        $this->assertDatabaseHas('audit_logs', ['action' => 'purchase.payment_recorded', 'subject_id' => $payment]);

        $this->postJson('/api/staff/team', [
            'name' => 'Purchasing agent', 'email' => 'buyer@team.test',
            'password' => 'long-fixture-password', 'role' => 'purchasing_manager',
        ])->assertSuccessful();
        $this->app['auth']->forgetGuards();
        $buyer = $this->postJson('/api/login', ['email' => 'buyer@team.test', 'password' => 'long-fixture-password'])->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($buyer)->getJson('/api/staff/purchases')->assertOk()->assertJsonMissingPath('orders.0.supplier_payments');
        $this->postJson($endpoint.'/payments', $request)->assertForbidden();
    }
}
