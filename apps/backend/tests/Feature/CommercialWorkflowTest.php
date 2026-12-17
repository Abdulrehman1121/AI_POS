<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Product;
use Database\Seeders\RestaurantDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CommercialWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_consent_and_point_adjustments_are_auditable_and_tenant_scoped(): void
    {
        $this->loginOwner();
        $payload = ['name' => 'Test customer', 'email' => 'buyer@example.test', 'idempotency_key' => (string) Str::uuid()];
        $id = $this->postJson('/api/staff/customers', $payload)->assertOk()->json('id');
        $this->postJson('/api/staff/customers', $payload)->assertOk()->assertJsonPath('id', $id);
        $consent = '/api/staff/customers/'.$id.'/consent';
        $this->postJson($consent, ['granted' => true])->assertNoContent();
        $this->postJson($consent, ['granted' => true])->assertNoContent();
        $this->postJson($consent, ['granted' => false])->assertNoContent();
        $this->assertDatabaseCount('customer_consents', 2);

        $loyalty = '/api/staff/customers/'.$id.'/loyalty';
        $credit = ['points' => 20, 'reason' => 'Welcome credit', 'idempotency_key' => (string) Str::uuid()];
        $this->postJson($loyalty, $credit)->assertOk()->assertJsonPath('points', 20);
        $this->postJson($loyalty, $credit)->assertOk()->assertJsonPath('points', 20);
        $this->postJson($loyalty, ['points' => -21, 'reason' => 'Attempted redemption', 'idempotency_key' => (string) Str::uuid()])->assertUnprocessable();
        $this->assertDatabaseCount('loyalty_transactions', 1);
        $this->getJson('/api/staff/customers')->assertOk()->assertJsonPath('0.marketing_consent', false);

        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/login', ['email' => 'owner2@demo.test', 'password' => 'local-validation-only'])->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson($consent, ['granted' => true])->assertNotFound();
        $this->getJson('/api/staff/customers')->assertOk()->assertJsonCount(0);
    }

    public function test_only_approved_expenses_enter_the_branch_report_and_coupon_can_close_a_zero_bill(): void
    {
        $this->loginOwner();
        $expense = [
            'description' => 'Test maintenance', 'category' => 'Supplies', 'amount_minor' => 1000,
            'spent_on' => now('Asia/Karachi')->format('Y-m-d'), 'idempotency_key' => (string) Str::uuid(),
        ];
        $id = $this->postJson('/api/staff/expenses', $expense)->assertOk()->json('id');
        $this->getJson('/api/staff/reports/sales')->assertOk()->assertJsonPath('approved_expenses_minor', 0);
        $this->postJson('/api/staff/expenses/'.$id.'/decision', ['status' => 'approved'])->assertNoContent();
        $this->postJson('/api/staff/expenses/'.$id.'/decision', ['status' => 'rejected'])->assertConflict();
        $this->getJson('/api/staff/reports/sales')->assertOk()->assertJsonPath('approved_expenses_minor', 1000);

        $coupon = ['code' => 'COMP100', 'name' => 'Complimentary order', 'percent' => 100, 'usage_limit' => 1];
        $this->postJson('/api/staff/promotions', $coupon)->assertCreated();
        $product = Product::query()->where('slug', 'chicken-biryani')->firstOrFail();
        $order = ['idempotency_key' => (string) Str::uuid(), 'coupon' => 'COMP100',
            'lines' => [['product_id' => $product->id, 'qty' => 1]],
        ];
        $orderId = $this->postJson('/api/staff/orders', $order)->assertOk()->assertJsonPath('order.total_minor', 0)->json('order.id');
        $this->postJson('/api/staff/orders', $order)->assertOk()->assertJsonPath('order.id', $orderId);
        $this->postJson('/api/staff/orders', array_replace($order, ['idempotency_key' => (string) Str::uuid()]))->assertUnprocessable();
        $this->postJson('/api/staff/orders/'.$orderId.'/invoice')->assertSuccessful()->assertJsonPath('status', 'paid');
        foreach (['preparing', 'ready', 'served'] as $status) {
            $this->postJson('/api/staff/orders/'.$orderId.'/transition', ['status' => $status])->assertOk();
        }
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'status' => 'completed']);
        $this->assertDatabaseCount('payments', 0);
    }

    private function loginOwner(): void
    {
        putenv('RESTAURANT_DEMO_PASSWORD=local-validation-only');
        $this->seed(RestaurantDemoSeeder::class);
        $token = $this->postJson('/api/login', ['email' => 'owner1@demo.test', 'password' => 'local-validation-only'])->assertOk()->json('token');
        $this->withToken($token);
    }
}
