<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\Ingredient;
use App\Models\InventoryLocation;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\InventoryService;
use App\Services\SettingStore;
use Database\Seeders\RestaurantDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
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

    public function test_pickup_and_delivery_quote_zone_fee_and_protect_contact_details(): void
    {
        $this->loginOwner();
        $zone = $this->postJson('/api/staff/delivery/zones', [
            'name' => 'Test zone', 'fee_minor' => 6000, 'min_order_minor' => 5000,
        ])->assertCreated()->json('id');
        $product = Product::query()->where('slug', 'chicken-biryani')->firstOrFail();
        $payload = [
            'idempotency_key' => (string) Str::uuid(),
            'lines' => [['product_id' => $product->id, 'qty' => 1]],
            'fulfillment' => ['channel' => 'delivery', 'name' => 'Example order contact',
                'phone' => '0000000000', 'address' => 'Test address', 'zone_id' => $zone, 'expected_fee_minor' => 6000],
        ];
        $id = $this->postJson('/api/staff/orders', $payload)->assertOk()
            ->assertJsonPath('order.delivery_fee_minor', 6000)->assertJsonMissingPath('order.fulfillment_details')->json('order.id');
        $this->assertStringNotContainsString('Test address', Order::query()->findOrFail($id)->getRawOriginal('fulfillment_details'));
        $this->getJson('/api/staff/dispatch')->assertOk()->assertJsonPath('0.fulfillment_details.address', 'Test address');
        $this->postJson('/api/staff/orders', $payload)->assertOk()->assertJsonPath('order.id', $id);

        $pickup = $this->postJson('/api/staff/orders', array_replace($payload, [
            'idempotency_key' => (string) Str::uuid(), 'fulfillment' => ['channel' => 'pickup', 'name' => 'Pickup tester'],
        ]))->assertOk()->json('order');
        foreach (['preparing', 'ready'] as $status) {
            $this->postJson('/api/staff/orders/'.$pickup['id'].'/transition', ['status' => $status])->assertOk();
        }
        $this->postJson('/api/staff/orders/'.$pickup['id'].'/transition', ['status' => 'served'])->assertUnprocessable();
        $this->getJson('/api/staff/dispatch')->assertOk()->assertJsonMissingPath('0.pickup_token');
        $this->getJson('/api/staff/orders')->assertOk()->assertJsonMissingPath('0.pickup_token');
        $handover = '/api/staff/dispatch/'.$pickup['id'].'/complete';
        $this->postJson($handover, ['pickup_token' => 'WRONG'])->assertUnprocessable();
        $this->postJson($handover, ['pickup_token' => $pickup['pickup_token']])->assertNoContent();
        $this->assertDatabaseHas('orders', ['id' => $pickup['id'], 'status' => 'served']);
    }

    public function test_drawer_adjustments_are_idempotent_and_variances_require_an_independent_branch_reviewer(): void
    {
        $this->loginOwner();
        $ownerToken = substr($this->defaultHeaders['Authorization'], 7);
        $otherToken = $this->loginFor('owner2@demo.test', 'local-validation-only');
        $this->app['auth']->forgetGuards();
        $registrations = $this->withToken($ownerToken)->getJson('/api/staff/registers')->assertOk();
        $register = $registrations->json('registers.0.id');
        $this->postJson('/api/staff/team', [
            'name' => 'Test Cashier', 'email' => 'test-cashier@example.test',
            'password' => 'test-cashier-password', 'role' => 'cashier',
        ])->assertSuccessful();
        $cashierToken = $this->loginFor('test-cashier@example.test', 'test-cashier-password');
        $session = $this->withToken($cashierToken)->postJson('/api/staff/registers/'.$register.'/open', ['opening_minor' => 10000])->assertCreated()->json('id');
        $route = '/api/staff/register-sessions/'.$session;
        $adjustment = ['amount_minor' => -2500, 'reason' => 'Change transferred', 'idempotency_key' => (string) Str::uuid()];
        $this->postJson($route.'/adjustments', $adjustment)->assertSuccessful();
        $this->postJson($route.'/adjustments', $adjustment)->assertSuccessful();
        $this->postJson($route.'/adjustments', array_replace($adjustment, ['amount_minor' => -2501]))->assertConflict();
        $this->postJson($route.'/adjustments', array_replace($adjustment, ['amount_minor' => -8000, 'idempotency_key' => (string) Str::uuid()]))->assertUnprocessable();
        $this->assertDatabaseCount('cash_movements', 1);
        $close = ['actual_minor' => 7800, 'notes' => 'Counted twice'];
        $this->postJson($route.'/close', $close)->assertOk()->assertJsonPath('variance_minor', 300);
        $this->postJson($route.'/close', $close)->assertOk()->assertJsonPath('variance_minor', 300);
        $this->postJson($route.'/adjustments', $adjustment)->assertSuccessful();
        $review = ['note' => 'Verified against paper count'];
        $this->postJson($route.'/review', $review)->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->withToken($otherToken)->postJson($route.'/review', $review)->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->withToken($ownerToken)->getJson('/api/staff/registers')->assertOk()->assertJsonPath('reviews.0.id', $session);
        $this->postJson($route.'/review', $review)->assertNoContent();
        $this->postJson($route.'/review', $review)->assertNoContent();
        $this->postJson($route.'/review', ['note' => 'Changed after approval'])->assertConflict();
        $this->assertDatabaseHas('cash_sessions', ['id' => $session, 'variance_minor' => 300, 'variance_review_note' => $review['note']]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'register.variance.approved', 'subject_id' => $session]);
        $this->getJson('/api/staff/registers')->assertOk()->assertJsonCount(0, 'reviews');
    }

    public function test_ledger_export_uses_the_business_day_and_excludes_other_branches(): void
    {
        $this->loginOwner();
        $owner = User::query()->where('email', 'owner1@demo.test')->firstOrFail();
        $other = User::query()->where('email', 'owner2@demo.test')->firstOrFail();
        foreach ([
            [$owner, '2026-04-10 18:59:59', 1000],
            [$owner, '2026-04-10 19:00:00', 2000],
            [$other, '2026-04-11 02:00:00', 3000],
            [$owner, '2026-04-11 19:00:00', 4000],
        ] as [$user, $postedAt, $amount]) {
            DB::table('ledger_entries')->insert([
                'restaurant_id' => $user->restaurant_id, 'branch_id' => $user->branch_id,
                'account' => 'revenue', 'direction' => 'credit', 'amount_minor' => $amount,
                'created_at' => $postedAt, 'updated_at' => $postedAt, 'memo' => 'Private reference',
            ]);
        }
        $response = $this->getJson('/api/staff/reports/ledger.csv?date=2026-04-11')->assertOk()
            ->assertDownload('branch-ledger-2026-04-11.csv');
        $rows = explode("\n", trim($response->streamedContent()));
        $this->assertCount(2, $rows);
        $this->assertStringContainsString('2026-04-11T00:00:00+05:00,,,,,revenue,credit,2000', $rows[1]);
        $this->assertStringNotContainsString('Private reference', implode("\n", $rows));
        $this->getJson('/api/staff/reports/ledger.csv?date=2026-04-31')->assertUnprocessable();
    }

    public function test_business_advisor_uses_branch_aggregates_and_falls_back_when_groq_is_unavailable(): void
    {
        $this->loginOwner();
        config(['advisors.business' => true, 'advisors.groq_key' => 'fake-key']);
        Http::preventStrayRequests();
        Http::fake(['api.groq.com/*' => Http::sequence()
            ->push(['choices' => [['message' => ['content' => '{"summary":"Daily branch summary."}']]]])
            ->push([], 503)]);
        $input = ['date' => '2026-04-11', 'online' => true];
        $this->postJson('/api/staff/reports/advice', $input)->assertOk()->assertJsonPath('source', 'groq')
            ->assertJsonPath('summary', 'Daily branch summary.');
        $this->postJson('/api/staff/reports/advice', $input)->assertOk()->assertJsonPath('source', 'local');
        Http::assertSent(function ($request) {
            $facts = json_decode($request['messages'][1]['content'], true, flags: JSON_THROW_ON_ERROR);

            return $facts['date'] === '2026-04-11' && isset($facts['net_sales_minor'], $facts['verified_payment_count'])
                && ! isset($facts['restaurant_id'], $facts['branch_id'], $facts['customers']);
        });
    }

    public function test_stock_adjustments_keep_lot_and_branch_totals_in_sync(): void
    {
        $this->loginOwner();
        $balance = $this->getJson('/api/staff/inventory/balances')->assertOk()->json('0');
        $base = '/api/staff/inventory/balances/'.$balance['id'];
        $add = [
            'action' => 'add', 'quantity' => 7, 'unit_cost_minor' => 120, 'reason' => 'Correct opening count',
            'idempotency_key' => (string) Str::uuid(),
        ];
        $first = $this->postJson($base.'/adjustments', $add)->assertCreated();
        $batch = $first->json('batch_id');
        $first->assertJsonPath('cost_minor', 840);
        $this->postJson($base.'/adjustments', $add)->assertOk()->assertJsonPath('id', $first->json('id'));
        $this->postJson($base.'/adjustments', array_replace($add, ['quantity' => 8]))->assertConflict();
        $this->postJson($base.'/adjustments', array_replace($add, ['expires_on' => '2020-01-01', 'idempotency_key' => (string) Str::uuid()]))
            ->assertUnprocessable();
        $discard = [
            'action' => 'discard', 'quantity' => 3, 'lot_id' => $batch, 'reason' => 'Damaged package',
            'idempotency_key' => (string) Str::uuid(),
        ];
        $this->postJson($base.'/adjustments', $discard)->assertCreated()->assertJsonPath('quantity_base', -3);
        $this->postJson($base.'/adjustments', $discard)->assertOk();
        $this->postJson($base.'/adjustments', array_replace($discard, ['quantity' => 5, 'idempotency_key' => (string) Str::uuid()]))
            ->assertUnprocessable();
        $lots = $this->getJson($base.'/lots')->assertOk()->json('lots');
        $this->assertSame(4, collect($lots)->firstWhere('id', $batch)['quantity_remaining']);
        $this->assertDatabaseHas('inventory_balances', ['id' => $balance['id'], 'quantity_base' => $balance['quantity_base'] + 4]);

        $other = $this->loginFor('owner2@demo.test', 'local-validation-only');
        $this->withToken($other)->getJson($base.'/lots')->assertNotFound();
        $this->postJson($base.'/adjustments', $discard)->assertNotFound();
    }

    public function test_attendance_replays_preserve_shifts_and_only_branch_managers_can_end_other_shifts(): void
    {
        $this->loginOwner();
        $owner = $this->loginFor('owner1@demo.test', 'local-validation-only');
        $outside = $this->loginFor('owner2@demo.test', 'local-validation-only');
        $this->withToken($owner)->postJson('/api/staff/team', [
            'name' => 'Attendance cashier', 'email' => 'attendance@test.example',
            'password' => 'long-attendance-password', 'role' => 'cashier',
        ])->assertSuccessful();
        $staff = $this->loginFor('attendance@test.example', 'long-attendance-password');
        $this->withToken($staff);
        $entry = ['idempotency_key' => (string) Str::uuid()];
        $clock = '/api/staff/attendance/clock-in';
        $shift = $this->postJson($clock, $entry)->assertCreated()->json('id');
        $this->postJson($clock, $entry)->assertOk()->assertJsonPath('id', $shift);
        $this->postJson($clock, ['idempotency_key' => (string) Str::uuid()])->assertConflict();
        $this->getJson('/api/staff/attendance')->assertOk()->assertJsonPath('open.id', $shift)->assertJsonCount(0, 'branch');
        $end = '/api/staff/attendance/'.$shift.'/clock-out';

        $this->app['auth']->forgetGuards();
        $this->withToken($outside)->postJson($end, ['reason' => 'Outside branch'])->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->withToken($owner)->postJson($end)->assertUnprocessable();
        $this->postJson($end, ['reason' => 'Confirmed at handover'])->assertOk();
        $this->getJson('/api/staff/attendance')->assertOk()->assertJsonPath('branch.0.employee.name', 'Attendance cashier');

        $this->app['auth']->forgetGuards();
        $this->withToken($staff)->postJson($clock, $entry)->assertOk()->assertJsonPath('id', $shift);
        $this->getJson('/api/staff/attendance')->assertOk()->assertJsonPath('open', null)->assertJsonCount(1, 'history');
        $this->assertDatabaseCount('attendance_records', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'attendance.clocked_out', 'subject_id' => $shift]);
    }

    public function test_floor_position_updates_only_coordinates_and_rejects_stale_drags(): void
    {
        $this->loginOwner();
        $owner = User::query()->where('email', 'owner1@demo.test')->firstOrFail();
        $table = DiningTable::query()->where('branch_id', $owner->branch_id)->firstOrFail();
        $outside = DiningTable::query()->where('restaurant_id', '!=', $owner->restaurant_id)->firstOrFail();
        $position = ['floor_id' => $table->floor_id, 'previous_x' => $table->pos_x, 'previous_y' => $table->pos_y, 'pos_x' => 95, 'pos_y' => 112];
        $this->postJson('/api/staff/floor-plan/tables/'.$outside->id.'/position', $position)->assertNotFound();

        $url = '/api/staff/floor-plan/tables/'.$table->id.'/position';
        $this->postJson($url, $position)->assertOk()->assertJsonPath('name', $table->name)->assertJsonPath('pos_x', 95);
        $this->postJson($url, $position)->assertOk();
        $this->postJson($url, array_replace($position, ['pos_x' => 96]))->assertConflict();
        $this->assertDatabaseHas('dining_tables', ['id' => $table->id, 'pos_x' => 95, 'pos_y' => 112, 'capacity' => $table->capacity]);
    }

    public function test_stock_expiry_alerts_follow_the_branch_calendar_and_deduplicate_each_phase(): void
    {
        $this->loginOwner();
        $ingredient = Ingredient::query()->where('sku', 'DEMO-CHICKEN')->firstOrFail();
        $location = InventoryLocation::query()->where('restaurant_id', $ingredient->restaurant_id)->firstOrFail();
        $businessNow = Carbon::parse('2026-12-17 23:30', 'Asia/Karachi');
        $this->travelTo($businessNow);
        $lot = app(InventoryService::class)->receive(
            $ingredient->restaurant_id, $location->branch_id, $location->id, $ingredient->id,
            10, 100, '2026-12-21', 'purchase',
        );
        $this->artisan('inventory:expiry-alerts')->assertSuccessful();
        $this->assertDatabaseMissing('activity_notifications', ['dedupe_key' => 'stock.expiring:'.$lot->id]);
        $this->travelTo($businessNow->copy()->addHour());
        $this->artisan('inventory:expiry-alerts')->assertSuccessful();
        $this->artisan('inventory:expiry-alerts')->assertSuccessful();
        $this->assertDatabaseCount('activity_notifications', 1);
        $this->assertDatabaseHas('activity_notifications', [
            'dedupe_key' => 'stock.expiring:'.$lot->id, 'branch_id' => $location->branch_id,
        ]);
        $this->travelTo($businessNow->copy()->addDays(5));
        $this->artisan('inventory:expiry-alerts')->assertSuccessful();
        $this->artisan('inventory:expiry-alerts')->assertSuccessful();
        $this->assertDatabaseCount('activity_notifications', 2);
        $this->assertDatabaseHas('activity_notifications', [
            'dedupe_key' => 'stock.expired:'.$lot->id, 'branch_id' => $location->branch_id,
        ]);
    }

    public function test_shift_schedule_is_branch_scoped_retry_safe_and_rejects_overlaps(): void
    {
        $this->loginOwner();
        $owner = $this->loginFor('owner1@demo.test', 'local-validation-only');
        $person = $this->withToken($owner)->postJson('/api/staff/team', [
            'name' => 'Schedule cashier', 'email' => 'schedule@test.example',
            'password' => 'long-schedule-password', 'role' => 'cashier',
        ])->assertSuccessful()->json('id');
        $start = now('Asia/Karachi')->addHours(3)->startOfMinute();
        $end = $start->copy()->addHours(4);
        $format = 'Y-m-d\TH:i';
        $route = '/api/staff/shifts';
        $data = [
            'staff_id' => $person, 'idempotency_key' => (string) Str::uuid(),
            'starts_at' => $start->format($format), 'ends_at' => $end->format($format),
        ];
        $id = $this->postJson($route, $data)->assertCreated()->json('id');
        $this->postJson($route, $data)->assertOk()->assertJsonPath('id', $id);
        $this->postJson($route, array_replace($data, ['idempotency_key' => (string) Str::uuid()]))->assertUnprocessable();
        $this->postJson($route, array_replace($data, ['ends_at' => $end->copy()->addHour()->format($format)]))->assertConflict();
        $shift = WorkShift::query()->findOrFail($id);
        $revision = [
            'starts_at' => $start->copy()->addHour()->format($format), 'ends_at' => $end->copy()->addHour()->format($format),
            'previous_start' => $shift->starts_at->timestamp, 'previous_end' => $shift->ends_at->timestamp,
        ];
        $this->postJson($route.'/'.$id, $revision)->assertOk();
        $this->postJson($route.'/'.$id, array_replace($revision, ['ends_at' => $end->copy()->addHours(2)->format($format)]))->assertConflict();

        $cashier = $this->loginFor('schedule@test.example', 'long-schedule-password');
        $this->withToken($cashier)->getJson($route)->assertOk()->assertJsonPath('mine.0.id', $id)->assertJsonCount(0, 'branch');
        $this->postJson($route.'/'.$id.'/cancel')->assertForbidden();
        $outside = $this->loginFor('owner2@demo.test', 'local-validation-only');
        $this->withToken($outside)->postJson($route.'/'.$id.'/cancel')->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->withToken($owner)->postJson($route.'/'.$id.'/cancel')->assertNoContent();
        $this->postJson($route.'/'.$id.'/cancel')->assertNoContent();
        $this->assertDatabaseCount('work_shifts', 1);
        $this->assertDatabaseHas('audit_logs', ['action' => 'staff.shift_cancelled', 'subject_id' => $id]);
        $this->getJson($route)->assertOk()->assertJsonCount(0, 'branch');
    }

    public function test_customer_export_excludes_internal_notes_and_requires_tenant_export_permission(): void
    {
        $this->loginOwner();
        $owner = $this->loginFor('owner1@demo.test', 'local-validation-only');
        $id = $this->withToken($owner)->postJson('/api/staff/customers', [
            'name' => 'Export test customer', 'email' => 'customer@example.test', 'idempotency_key' => (string) Str::uuid(),
        ])->assertOk()->json('id');
        $this->postJson('/api/staff/customers/'.$id.'/consent', ['granted' => true])->assertNoContent();
        $this->postJson('/api/staff/customers/'.$id.'/loyalty', [
            'points' => 15, 'reason' => 'Private staff note', 'idempotency_key' => (string) Str::uuid(),
        ])->assertOk();
        $path = '/api/staff/customers/'.$id.'/export';
        $export = $this->getJson($path)->assertOk()->assertDownload('customer-'.$id.'.json');
        $serialized = $export->streamedContent();
        $data = json_decode($serialized, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('customer@example.test', $data['customer']['email']);
        $this->assertTrue($data['consent'][0]['granted']);
        $this->assertSame(15, $data['loyalty_account']['points_balance']);
        $this->assertSame(15, $data['loyalty_transactions'][0]['points']);
        $this->assertStringNotContainsString('Private staff note', $serialized);
        $this->assertDatabaseHas('audit_logs', ['action' => 'customer.export_requested', 'subject_id' => $id]);

        $this->postJson('/api/staff/team', [
            'name' => 'Demo marketer', 'email' => 'marketing@test.example',
            'password' => 'long-marketing-password', 'role' => 'marketing_manager',
        ])->assertSuccessful();
        $marketer = $this->loginFor('marketing@test.example', 'long-marketing-password');
        $this->withToken($marketer)->getJson($path)->assertForbidden();
        $outside = $this->loginFor('owner2@demo.test', 'local-validation-only');
        $this->withToken($outside)->getJson($path)->assertNotFound();
    }

    public function test_pos_customer_link_is_tenant_scoped_and_part_of_the_order_retry_identity(): void
    {
        $this->loginOwner();
        $owner = $this->loginFor('owner1@demo.test', 'local-validation-only');
        $id = $this->withToken($owner)->postJson('/api/staff/customers', [
            'name' => 'Counter guest', 'email' => 'active@example.test', 'idempotency_key' => (string) Str::uuid(),
        ])->assertSuccessful()->json('id');
        $customer = $this->postJson('/api/staff/pos/customer-lookup', ['contact' => 'ACTIVE@example.test'])
            ->assertOk()->assertJsonPath('name', 'Counter guest')->assertJsonMissingPath('email')->json('public_id');
        $item = Product::query()->where('slug', 'chicken-biryani')->firstOrFail();
        $request = ['lines' => [['product_id' => $item->id, 'qty' => 1]], 'idempotency_key' => (string) Str::uuid(),
            'customer_public_id' => $customer];
        $this->postJson('/api/staff/orders', array_replace($request, ['customer_public_id' => (string) Str::uuid()]))->assertUnprocessable();
        $order = $this->postJson('/api/staff/orders', $request)->assertOk()->assertJsonPath('order.customer_id', $id)->json('order');
        $this->postJson('/api/staff/orders', $request)->assertOk()->assertJsonPath('order.id', $order['id']);
        $this->postJson('/api/staff/orders', array_diff_key($request, ['customer_public_id' => true]))->assertConflict();
        $this->getJson('/api/staff/customers/'.$id.'/history')->assertOk()->assertJsonPath('orders.0.number', $order['number']);

        $outside = $this->loginFor('owner2@demo.test', 'local-validation-only');
        $this->withToken($outside)->postJson('/api/staff/pos/customer-lookup', ['contact' => 'active@example.test'])->assertNotFound();
        $this->getJson('/api/staff/customers/'.$id.'/history')->assertNotFound();
    }

    public function test_verified_split_payments_award_points_and_refunds_reverse_them_once(): void
    {
        $this->loginOwner();
        $owner = User::query()->where('email', 'owner1@demo.test')->firstOrFail();
        $customerId = $this->postJson('/api/staff/customers', [
            'name' => 'Loyalty counter guest', 'email' => 'loyalty@example.test', 'idempotency_key' => (string) Str::uuid(),
        ])->assertSuccessful()->json('id');
        $customer = $this->postJson('/api/staff/pos/customer-lookup', ['contact' => 'loyalty@example.test'])
            ->assertOk()->json('public_id');
        $item = Product::query()->where('slug', 'chicken-biryani')->firstOrFail();
        $order = $this->postJson('/api/staff/orders', [
            'lines' => [['product_id' => $item->id, 'qty' => 1]], 'idempotency_key' => (string) Str::uuid(),
            'customer_public_id' => $customer,
        ])->assertOk()->json('order.id');
        app(SettingStore::class)->put('loyalty_points_per_100_rupees', 7, $owner->restaurant_id, $owner->branch_id);
        $invoices = $this->postJson('/api/staff/orders/'.$order.'/split', ['guests' => 2])->assertOk()->json();

        $verified = [];
        foreach ($invoices as $index => $invoice) {
            $id = $this->postJson('/api/staff/invoices/'.$invoice['id'].'/pay', [
                'amount_minor' => $invoice['total_minor'], 'method' => 'raast', 'reference' => 'LOY-'.$index,
                'idempotency_key' => (string) Str::uuid(),
            ])->assertOk()->json('id');
            $this->assertDatabaseCount('loyalty_transactions', $index);
            $this->postJson('/api/staff/payments/'.$id.'/verify')->assertOk();
            $this->postJson('/api/staff/payments/'.$id.'/verify')->assertOk();
            $verified[] = $id;
        }
        $this->assertDatabaseCount('loyalty_transactions', 2);
        $this->assertDatabaseHas('loyalty_accounts', ['customer_id' => $customerId, 'points_balance' => 4]);
        $adjust = '/api/staff/customers/'.$customerId.'/loyalty';
        $this->postJson($adjust, ['points' => -4, 'reason' => 'Redeemed', 'idempotency_key' => (string) Str::uuid()])->assertOk();
        $refund = ['amount_minor' => $invoices[0]['total_minor'], 'reason' => 'Reversed one share', 'idempotency_key' => (string) Str::uuid()];
        $path = '/api/staff/payments/'.$verified[0].'/refund';
        $first = $this->postJson($path, $refund)->assertSuccessful()->json('id');
        $this->postJson($path, $refund)->assertSuccessful()->assertJsonPath('id', $first);
        $this->assertDatabaseHas('loyalty_transactions', ['reference_id' => $order, 'points' => -2, 'reason' => 'order_refund']);
        $this->assertDatabaseHas('loyalty_accounts', ['customer_id' => $customerId, 'points_balance' => -2]);
        $this->postJson($adjust, ['points' => 1, 'reason' => 'Manual credit', 'idempotency_key' => (string) Str::uuid()])
            ->assertOk()->assertJsonPath('points', -1);
    }

    public function test_restaurant_export_spans_its_branches_without_including_other_tenants_or_secrets(): void
    {
        $this->loginOwner();
        $owner = User::query()->where('email', 'owner1@demo.test')->firstOrFail();
        $branch = Branch::query()->create([
            'restaurant_id' => $owner->restaurant_id, 'name' => 'Second export branch', 'code' => 'EXPORT',
            'public_id' => (string) Str::uuid(),
        ]);
        app(SettingStore::class)->put('export_fixture_secret', 'do-not-export-this-value', $owner->restaurant_id, null, true);
        $uri = '/api/staff/reports/restaurant-export';
        $response = $this->getJson($uri)->assertOk()->assertDownload('restaurant-data.json');
        $serialized = $response->streamedContent();
        $data = json_decode($serialized, true, flags: JSON_THROW_ON_ERROR);
        $this->assertContains($branch->id, array_column($data['records']['branches'], 'id'));
        $this->assertCount(2, $data['records']['branches']);
        $this->assertNotEmpty($data['records']['products']);
        $this->assertNotEmpty($data['records']['product_variations']);
        $this->assertArrayHasKey('ledger_entries', $data['records']);
        $this->assertArrayNotHasKey('users', $data['records']);
        $this->assertStringNotContainsString('export_fixture_secret', $serialized);
        $this->assertDatabaseHas('audit_logs', ['action' => 'restaurant.export_requested', 'subject_id' => $owner->restaurant_id]);

        $this->postJson('/api/staff/team', [
            'name' => 'Report cashier', 'email' => 'export-cashier@example.test',
            'password' => 'long-report-password', 'role' => 'cashier',
        ])->assertSuccessful();
        $cashier = $this->loginFor('export-cashier@example.test', 'long-report-password');
        $this->withToken($cashier)->getJson($uri)->assertForbidden();
    }

    private function loginFor(string $email, string $password): string
    {
        $this->app['auth']->forgetGuards();
        $token = $this->postJson('/api/login', compact('email', 'password'))->assertOk()->json('token');
        $this->app['auth']->forgetGuards();

        return $token;
    }

    private function loginOwner(): void
    {
        putenv('RESTAURANT_DEMO_PASSWORD=local-validation-only');
        $this->seed(RestaurantDemoSeeder::class);
        $token = $this->postJson('/api/login', ['email' => 'owner1@demo.test', 'password' => 'local-validation-only'])->assertOk()->json('token');
        $this->withToken($token);
    }
}
