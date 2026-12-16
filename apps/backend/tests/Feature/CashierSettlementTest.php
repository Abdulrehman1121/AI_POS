<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\CashRegister;
use App\Models\Product;
use App\Models\User;
use Database\Seeders\RestaurantDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CashierSettlementTest extends TestCase
{
    use RefreshDatabase;

    public function test_split_cash_and_manual_digital_payment_settle_once(): void
    {
        putenv('RESTAURANT_DEMO_PASSWORD=local-validation-only');
        $this->seed(RestaurantDemoSeeder::class);
        $owner = User::query()->where('email', 'owner1@demo.test')->firstOrFail();
        $register = CashRegister::query()->where('branch_id', $owner->branch_id)->firstOrFail();
        $product = Product::query()->where('restaurant_id', $owner->restaurant_id)->where('slug', 'chicken-biryani')->firstOrFail();
        $token = $this->postJson('/api/login', ['email' => $owner->email, 'password' => 'local-validation-only'])
            ->assertOk()->json('token');
        $this->withToken($token);
        $session = $this->postJson('/api/staff/registers/'.$register->id.'/open', ['opening_minor' => 100000])
            ->assertCreated()->json('id');

        $order = $this->postJson('/api/staff/orders', [
            'idempotency_key' => (string) Str::uuid(),
            'lines' => [['product_id' => $product->id, 'qty' => 1]],
        ])->assertOk()->json('order');
        foreach (['preparing', 'ready', 'served'] as $status) {
            $this->postJson('/api/staff/orders/'.$order['id'].'/transition', ['status' => $status])->assertOk();
        }

        $orderRoute = '/api/staff/orders/'.$order['id'];
        $shares = $this->postJson($orderRoute.'/split', ['guests' => 2])->assertOk()->json();
        $this->assertSame($order['total_minor'], array_sum(array_column($shares, 'total_minor')));
        $cash = [
            'method' => 'cash',
            'amount_minor' => $shares[0]['total_minor'],
            'tendered_minor' => $shares[0]['total_minor'] + 125,
            'idempotency_key' => (string) Str::uuid(),
        ];
        $cashRoute = '/api/staff/invoices/'.$shares[0]['id'].'/pay';
        $cashId = $this->postJson($cashRoute, $cash)->assertOk()->assertJsonPath('change_minor', 125)->json('id');
        $this->postJson($cashRoute, $cash)->assertOk()->assertJsonPath('id', $cashId);
        $this->assertDatabaseHas('orders', ['id' => $order['id'], 'status' => 'served']);

        $digitalRoute = '/api/staff/invoices/'.$shares[1]['id'].'/pay';
        $this->postJson($digitalRoute, $cash)->assertConflict();
        $digitalId = $this->postJson($digitalRoute, [
            'method' => 'raast',
            'amount_minor' => $shares[1]['total_minor'],
            'reference' => 'DEMO-TEST-REF',
            'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()->assertJsonPath('status', 'pending_verification')->json('id');
        $this->postJson($orderRoute.'/split', ['guests' => 3])->assertUnprocessable();
        $this->postJson('/api/staff/payments/'.$digitalId.'/verify')->assertOk()->assertJsonPath('status', 'verified');
        $this->postJson('/api/staff/payments/'.$digitalId.'/verify')->assertOk();
        $this->assertDatabaseHas('orders', ['id' => $order['id'], 'status' => 'completed']);
        $this->assertDatabaseCount('payments', 2);
        $this->assertDatabaseCount('cash_movements', 1);
        $this->getJson('/api/staff/reports/sales')
            ->assertOk()
            ->assertJsonPath('verified_payment_count', 2)
            ->assertJsonPath('verified_payments_minor', $order['total_minor']);

        $this->postJson('/api/staff/register-sessions/'.$session.'/close', [
            'actual_minor' => 100000 + $shares[0]['total_minor'],
        ])->assertOk()->assertJsonPath('variance_minor', 0);
    }
}
