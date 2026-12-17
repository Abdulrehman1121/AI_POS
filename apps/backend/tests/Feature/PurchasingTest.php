<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Ingredient;
use App\Models\InventoryLocation;
use Database\Seeders\RestaurantDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PurchasingTest extends TestCase
{
    use RefreshDatabase;

    public function test_receiving_an_approved_purchase_adds_stock_once(): void
    {
        putenv('RESTAURANT_DEMO_PASSWORD=local-validation-only');
        $this->seed(RestaurantDemoSeeder::class);
        $token = $this->postJson('/api/login', ['email' => 'owner1@demo.test', 'password' => 'local-validation-only'])->assertOk()->json('token');
        $this->withToken($token);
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
}
