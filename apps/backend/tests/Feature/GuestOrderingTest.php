<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DiningTable;
use App\Models\InventoryMovement;
use App\Models\KitchenStation;
use App\Models\Product;
use App\Models\ProductBranchPrice;
use App\Models\ServiceRequest;
use App\Models\StockBatch;
use App\Models\TableSession;
use App\Models\User;
use App\Services\InventoryService;
use Database\Seeders\RestaurantDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class GuestOrderingTest extends TestCase
{
    use RefreshDatabase;

    private DiningTable $table;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        putenv('RESTAURANT_DEMO_PASSWORD=local-validation-only');
        $this->seed(RestaurantDemoSeeder::class);
        $owner = User::query()->where('email', 'owner1@demo.test')->firstOrFail();
        $this->table = DiningTable::query()->where('branch_id', $owner->branch_id)->firstOrFail();
        $this->product = Product::query()->where('restaurant_id', $owner->restaurant_id)->firstOrFail();
    }

    public function test_guest_retries_create_one_order_and_one_kitchen_ticket(): void
    {
        $token = $this->joinTable();
        $payload = [
            'idempotency_key' => (string) Str::uuid(),
            'lines' => [[
                'product_id' => $this->product->id,
                'qty' => 2,
                'expected_unit_price_minor' => (int) $this->product->price_minor,
                'note' => 'Serve separately',
            ]],
        ];

        $first = $this->withToken($token)->postJson('/api/guest/orders', $payload)
            ->assertOk()->assertJsonPath('replay', false)
            ->assertJsonPath('order.items.0.note', 'Serve separately');
        $this->withToken($token)->postJson('/api/guest/orders', $payload)
            ->assertOk()->assertJsonPath('replay', true)
            ->assertJsonPath('order.id', $first->json('order.id'));

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('kitchen_tickets', 1);
        $this->assertDatabaseCount('order_items', 1);
    }

    public function test_preparation_deducts_demo_recipe_stock_once(): void
    {
        $opened = $this->openTable();
        $token = $this->postJson('/api/menu/'.$this->table->public_id.'/join', ['pin' => $opened['pin']])
            ->assertOk()->json('token');
        $created = $this->withToken($token)->postJson('/api/guest/orders', [
            'idempotency_key' => (string) Str::uuid(),
            'lines' => [['product_id' => $this->product->id, 'qty' => 2]],
        ])->assertOk()->json('order');
        $staffToken = $this->postJson('/api/login', ['email' => 'owner1@demo.test', 'password' => 'local-validation-only'])
            ->assertOk()->json('token');
        $openingLot = StockBatch::query()->where('restaurant_id', $this->table->restaurant_id)->firstOrFail();
        $expired = app(InventoryService::class)->receive(
            $this->table->restaurant_id, $this->table->branch_id, $openingLot->location_id, $openingLot->ingredient_id,
            1000, 200, '2020-01-01', 'test_fixture',
        );

        $this->withToken($staffToken)->postJson('/api/staff/orders/'.$created['id'].'/transition', ['status' => 'preparing'])->assertOk();
        $this->withToken($staffToken)->postJson('/api/staff/orders/'.$created['id'].'/transition', ['status' => 'preparing'])->assertOk();
        $this->assertDatabaseHas('inventory_balances', ['location_id' => $openingLot->location_id, 'quantity_base' => 99800]);
        $this->assertDatabaseHas('stock_batches', ['id' => $expired->id, 'quantity_remaining' => 1000]);
        $this->assertDatabaseHas('inventory_movements', ['kind' => 'consumption', 'quantity_base' => -1200, 'cost_minor' => 96000]);
        $this->assertDatabaseCount('inventory_movements', 3);
    }

    public function test_cancelling_with_a_stock_return_reverses_the_original_lots_once(): void
    {
        $staff = $this->postJson('/api/login', [
            'email' => 'owner1@demo.test', 'password' => 'local-validation-only',
        ])->assertOk()->json('token');
        $original = StockBatch::query()->where('restaurant_id', $this->table->restaurant_id)->firstOrFail();
        $lot = app(InventoryService::class)->receive(
            $original->restaurant_id, $this->table->branch_id, $original->location_id, $original->ingredient_id,
            200, 125, now('Asia/Karachi')->addDay()->toDateString(), 'purchase',
        );
        $order = $this->withToken($staff)->postJson('/api/staff/orders', [
            'idempotency_key' => (string) Str::uuid(), 'lines' => [['product_id' => $this->product->id, 'qty' => 1]],
        ])->assertOk()->json('order');
        $route = '/api/staff/orders/'.$order['id'].'/transition';
        $this->postJson($route, ['status' => 'preparing'])->assertOk();
        $deduction = InventoryMovement::query()->where('kind', 'consumption')->firstOrFail();
        $this->assertSame([$lot->id => 200, $original->id => 400], $deduction->lot_allocations);
        $this->assertSame(0, $lot->refresh()->quantity_remaining);
        $this->assertSame(99600, $original->refresh()->quantity_remaining);

        $cancel = ['status' => 'cancelled', 'restore_reason' => 'Unopened stock returned to cold storage'];
        $this->postJson($route, $cancel)->assertOk()->assertJsonPath('status', 'cancelled');
        $this->postJson($route, $cancel)->assertOk();
        $this->assertSame(200, $lot->refresh()->quantity_remaining);
        $this->assertSame(100000, $original->refresh()->quantity_remaining);
        $restoration = InventoryMovement::query()->where('kind', 'restoration')->sole();
        $this->assertSame($deduction->lot_allocations, $restoration->lot_allocations);
        $this->assertSame(-(int) $deduction->cost_minor, (int) $restoration->cost_minor);
        $this->assertDatabaseHas('inventory_balances', ['location_id' => $lot->location_id, 'quantity_base' => 100200]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'order.stock_restored', 'subject_id' => $order['items'][0]['id']]);
    }

    public function test_kitchen_timing_preserves_first_start_and_final_readiness(): void
    {
        $this->travelTo(Carbon::parse('2026-12-19 22:10:00', 'Asia/Karachi'));
        $staff = $this->postJson('/api/login', ['email' => 'owner1@demo.test', 'password' => 'local-validation-only'])
            ->assertOk()->json('token');
        $this->withToken($staff);
        $order = $this->postJson('/api/staff/orders', [
            'idempotency_key' => (string) Str::uuid(), 'lines' => [['product_id' => $this->product->id, 'qty' => 1]],
        ])->assertOk()->json('order');
        $path = '/api/staff/orders/'.$order['id'].'/transition';
        $this->travel(2)->minutes();
        $this->postJson($path, ['status' => 'preparing'])->assertOk();
        $this->travel(4)->minutes();
        $this->postJson($path, ['status' => 'ready'])->assertOk();
        $this->travel(1)->minute();
        $this->postJson($path, ['status' => 'preparing'])->assertOk();
        $this->travel(2)->minutes();
        $this->postJson($path, ['status' => 'ready'])->assertOk();
        $this->getJson('/api/staff/reports/kitchen?date=2026-12-19')->assertOk()
            ->assertJsonPath('stations.0.completed', 1)->assertJsonPath('stations.0.started_samples', 1)
            ->assertJsonPath('stations.0.average_queue_seconds', 120)->assertJsonPath('stations.0.average_turnaround_seconds', 540);
        $this->getJson('/api/staff/reports/kitchen?date=2026-12-20')->assertOk()->assertJsonPath('stations.0.tickets', 0);
        $outside = KitchenStation::query()->where('restaurant_id', '!=', $this->table->restaurant_id)->firstOrFail();
        $this->getJson('/api/staff/reports/kitchen?station_id='.$outside->id)->assertNotFound();
    }

    public function test_branch_menu_edit_and_customized_order_share_the_same_price(): void
    {
        $guest = $this->joinTable();
        $staff = $this->postJson('/api/login', ['email' => 'owner1@demo.test', 'password' => 'local-validation-only'])->assertOk()->json('token');
        $payload = ['branch_available' => true, 'branch_price_minor' => 200000, 'translations' => ['ur' => ['name' => 'چکن کڑاہی']]];
        $other = Product::query()->where('restaurant_id', '!=', $this->table->restaurant_id)->firstOrFail();
        $this->withToken($staff)->postJson('/api/staff/menu-editor/'.$other->id, $payload)->assertNotFound();
        $this->withToken($staff)->postJson('/api/staff/menu-editor/'.$this->product->id, $payload)->assertNoContent();
        $item = $this->getJson('/api/menu/'.$this->table->public_id)->assertOk()
            ->assertJsonPath('products.0.translations.0.name', 'چکن کڑاہی')->json('products.0');
        $modifier = $item['modifier_groups'][0]['options'][0]['id'];
        $large = collect($item['variations'])->firstWhere('name', 'Large')['id'];
        $line = ['product_id' => $this->product->id, 'qty' => 1, 'variation_id' => $large, 'modifier_ids' => [$modifier], 'expected_unit_price_minor' => 250000];
        $order = ['idempotency_key' => (string) Str::uuid(), 'lines' => [$line]];
        $this->withToken($guest)->postJson('/api/guest/orders', array_replace($order, ['lines' => [array_replace($line, ['modifier_ids' => [$modifier, $modifier]])]]))
            ->assertUnprocessable();
        $this->withToken($guest)->postJson('/api/guest/orders', $order)->assertOk()
            ->assertJsonPath('order.items.0.name_snapshot', 'Chicken Karahi · Large');
        $this->assertDatabaseHas('order_item_modifiers', ['modifier_id' => $modifier, 'price_delta_minor' => 10000]);
    }

    public function test_catalog_categories_and_variations_control_current_checkout(): void
    {
        $guest = $this->joinTable();
        $staff = $this->postJson('/api/login', ['email' => 'owner1@demo.test', 'password' => 'local-validation-only'])->assertOk()->json('token');
        $categoryData = ['name' => 'Test specials', 'service_role' => 'main', 'is_active' => true];
        $category = $this->withToken($staff)->postJson('/api/staff/menu-categories', $categoryData)->assertOk()->json('id');
        $dish = $this->postJson('/api/staff/menu-editor', ['name' => 'Test special', 'price_minor' => 5000, 'serves' => 1, 'category_id' => $category])
            ->assertOk()->json('id');
        $variationData = ['name' => 'Large', 'price_delta_minor' => 1700, 'is_default' => true, 'is_active' => true];
        $url = '/api/staff/menu-editor/'.$dish.'/variations';
        $variation = $this->postJson($url, $variationData)->assertOk()->json('id');
        $menu = $this->getJson('/api/menu/'.$this->table->public_id)->assertOk()->json('products');
        $added = collect($menu)->firstWhere('id', $dish);
        $this->assertSame($category, $added['category_id']);
        $this->assertSame($variation, $added['default_variation_id']);
        $this->assertSame(6700, $added['price_minor']);

        $optionInput = ['name' => 'Bread', 'price_delta_minor' => 400];
        $groupInput = ['name' => 'Side dish', 'min_select' => 1, 'max_select' => 1, 'options' => [$optionInput]];
        $groupRoute = '/api/staff/menu-editor/'.$dish.'/modifier-groups';
        $group = $this->postJson($groupRoute, $groupInput)->assertOk()->json('id');
        $staffMenu = $this->getJson('/api/staff/menu-editor')->assertOk()->json();
        $newOption = collect($staffMenu)->firstWhere('id', $dish)['modifier_groups'][0]['options'][0]['id'];
        $guestOrder = [
            'idempotency_key' => (string) Str::uuid(),
            'lines' => [['product_id' => $dish, 'variation_id' => $variation, 'qty' => 1, 'expected_unit_price_minor' => 7100]],
        ];
        $this->withToken($guest)->postJson('/api/guest/orders', $guestOrder)->assertUnprocessable();
        $guestOrder['lines'][0]['modifier_ids'] = [$newOption];
        $this->postJson('/api/guest/orders', $guestOrder)->assertOk()->assertJsonPath('order.items.0.modifiers.0.name_snapshot', 'Bread');
        $this->withToken($staff)->postJson($groupRoute.'/'.$group, array_replace($groupInput, [
            'options' => [array_replace($optionInput, ['id' => $newOption, 'price_delta_minor' => 500])],
        ]))->assertOk();
        $this->withToken($guest)->postJson('/api/guest/orders', array_replace($guestOrder, ['idempotency_key' => (string) Str::uuid()]))
            ->assertUnprocessable()->assertJsonPath('message', 'The price of Test special has changed. Review the updated menu before ordering.');
        $this->withToken($staff);
        $reuse = '/api/staff/menu-editor/'.$this->product->id.'/modifier-links/'.$group;
        $this->postJson($reuse, ['linked' => true])->assertNoContent();
        $this->postJson($reuse, ['linked' => true])->assertNoContent();
        $availability = '/api/staff/modifier-groups/'.$group.'/options/'.$newOption.'/availability';
        $this->postJson($availability, ['is_active' => false])->assertUnprocessable();
        $updatedGroup = array_replace($groupInput, [
            'min_select' => 0, 'options' => [array_replace($optionInput, ['id' => $newOption, 'price_delta_minor' => 500])],
        ]);
        $this->postJson($groupRoute.'/'.$group, $updatedGroup)->assertConflict();
        $this->postJson($groupRoute.'/'.$group, $updatedGroup + ['update_shared' => true])->assertOk();
        $this->postJson($availability, ['is_active' => false])->assertNoContent();
        $catalog = collect($this->getJson('/api/menu/'.$this->table->public_id)->assertOk()->json('products'));
        foreach ([$dish, $this->product->id] as $itemId) {
            $options = collect($catalog->firstWhere('id', $itemId)['modifier_groups'])->firstWhere('id', $group)['options'];
            $this->assertSame([], $options);
        }
        $this->withToken($guest)->postJson('/api/guest/orders', array_replace($guestOrder, ['idempotency_key' => (string) Str::uuid()]))
            ->assertUnprocessable()->assertJsonPath('message', 'A customization is not valid for Test special.');
        $this->withToken($staff)->postJson($availability, ['is_active' => true])->assertNoContent();
        $this->postJson($reuse, ['linked' => false])->assertNoContent();
        $this->postJson($url.'/'.$variation, array_replace($variationData, ['is_active' => false, 'is_default' => false]))->assertOk();
        $this->withToken($guest)->postJson('/api/guest/orders', [
            'idempotency_key' => (string) Str::uuid(),
            'lines' => [['product_id' => $dish, 'variation_id' => $variation, 'qty' => 1, 'expected_unit_price_minor' => 6700]],
        ])->assertUnprocessable();
        $this->withToken($staff)->postJson('/api/staff/menu-categories/'.$category, array_replace($categoryData, ['is_active' => false]))->assertOk();
        $this->getJson('/api/menu/'.$this->table->public_id)->assertOk()->assertJsonMissing(['id' => $dish]);
    }

    public function test_overnight_menu_hours_control_the_menu_and_stale_checkout(): void
    {
        $this->travelTo(Carbon::parse('2026-12-17 22:59:00', 'Asia/Karachi'));
        $guest = $this->joinTable();
        $staff = $this->postJson('/api/login', [
            'email' => 'owner1@demo.test', 'password' => 'local-validation-only',
        ])->assertOk()->json('token');
        $id = $this->product->category_id;
        $name = $this->product->category->name;
        $this->withToken($staff)->postJson('/api/staff/menu-categories/'.$id, [
            'name' => $name, 'service_role' => 'main', 'is_active' => true,
            'available_from' => '23:00', 'available_until' => '01:00',
        ])->assertOk();
        $menu = '/api/menu/'.$this->table->public_id;
        $listed = fn ($response) => collect($response->assertOk()->json('products'))->contains('id', $this->product->id);
        $this->assertFalse($listed($this->getJson($menu)));
        $this->travel(1)->minute();
        $this->assertTrue($listed($this->getJson($menu)));
        $this->travel(119)->minutes();
        $this->assertTrue($listed($this->getJson($menu)));
        $this->travel(1)->minute();
        $this->assertFalse($listed($this->getJson($menu)));
        $this->withToken($guest)->postJson('/api/guest/orders', [
            'idempotency_key' => (string) Str::uuid(),
            'lines' => [['product_id' => $this->product->id, 'qty' => 1]],
        ])->assertUnprocessable()->assertJsonPath('message', 'Chicken Karahi is not on the menu at this time.');
    }

    public function test_online_advisor_accepts_only_budgeted_current_menu_choices(): void
    {
        $token = $this->joinTable();
        config(['advisors.dining' => true, 'advisors.groq_key' => 'test-key']);
        Http::fakeSequence()
            ->push(['choices' => [['message' => ['content' => json_encode(['lines' => [['id' => $this->product->id, 'qty' => 1]]])]]]])
            ->push(['choices' => [['message' => ['content' => json_encode(['lines' => [['id' => $this->product->id, 'qty' => 50]]])]]]]);
        $payload = ['diners' => 3, 'budget_minor' => 250000];
        $this->withToken($token)->postJson('/api/guest/meal-advice', $payload)->assertOk()
            ->assertJsonPath('lines.0.id', $this->product->id);
        $this->postJson('/api/guest/meal-advice', $payload)->assertServiceUnavailable();
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('ai_request_logs', 2);
    }

    public function test_staff_cannot_open_a_table_from_another_restaurant(): void
    {
        $another = DiningTable::query()->where('restaurant_id', '!=', $this->table->restaurant_id)->firstOrFail();
        $token = $this->postJson('/api/login', ['email' => 'owner1@demo.test', 'password' => 'local-validation-only'])
            ->assertOk()->json('token');
        $this->withToken($token)->postJson('/api/staff/tables/'.$another->id.'/open', ['guests' => 2])->assertNotFound();
        $this->assertDatabaseCount('table_sessions', 0);
    }

    public function test_reconnect_requires_current_branch_price_and_menu_stays_tenant_scoped(): void
    {
        $token = $this->joinTable();
        $price = (int) $this->product->price_minor;
        ProductBranchPrice::query()->create([
            'branch_id' => $this->table->branch_id,
            'product_id' => $this->product->id,
            'price_minor' => $price + 1000,
        ]);

        $this->getJson('/api/menu/'.$this->table->public_id)->assertOk()
            ->assertJsonPath('restaurant.name', 'Urban Spice')
            ->assertJsonFragment(['id' => $this->product->id, 'price_minor' => $price + 1000])
            ->assertJsonMissing(['name' => 'Chicken Chow Mein']);
        $this->withToken($token)->postJson('/api/guest/orders', [
            'idempotency_key' => (string) Str::uuid(),
            'lines' => [['product_id' => $this->product->id, 'qty' => 1, 'expected_unit_price_minor' => $price]],
        ])->assertUnprocessable();
        $other = Product::query()->where('restaurant_id', '!=', $this->table->restaurant_id)->firstOrFail();
        $this->withToken($token)->postJson('/api/guest/orders', [
            'idempotency_key' => (string) Str::uuid(),
            'lines' => [['product_id' => $other->id, 'qty' => 1]],
        ])->assertUnprocessable();
        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('idempotency_records', 0);
    }

    public function test_table_transfer_moves_orders_and_open_service_without_replacing_guest_credentials(): void
    {
        $opened = $this->openTable();
        $guest = $this->postJson('/api/menu/'.$this->table->public_id.'/join', ['pin' => $opened['pin']])->assertOk()->json('token');
        $order = [
            'idempotency_key' => (string) Str::uuid(), 'lines' => [['product_id' => $this->product->id, 'qty' => 1]],
        ];
        $orderId = $this->withToken($guest)->postJson('/api/guest/orders', $order)->assertOk()->json('order.id');
        $requestId = $this->postJson('/api/guest/service', ['type' => 'water'])->assertCreated()->json('id');
        $staff = $this->postJson('/api/login', ['email' => 'owner1@demo.test', 'password' => 'local-validation-only'])->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $target = DiningTable::query()->where('branch_id', $this->table->branch_id)->whereKeyNot($this->table->id)->firstOrFail();
        $otherTenant = DiningTable::query()->where('restaurant_id', '!=', $this->table->restaurant_id)->firstOrFail();
        $route = '/api/staff/tables/'.$this->table->id.'/transfer';
        $transfer = ['destination_id' => $target->id, 'session_id' => $opened['session_id'], 'idempotency_key' => (string) Str::uuid()];

        $this->withToken($staff)->postJson($route, array_replace($transfer, ['destination_id' => $otherTenant->id]))->assertNotFound();
        $this->postJson($route, $transfer)->assertNoContent();
        $this->postJson($route, $transfer)->assertNoContent();
        $this->assertDatabaseHas('orders', ['id' => $orderId, 'dining_table_id' => $target->id]);
        $this->assertDatabaseHas('service_requests', ['id' => $requestId, 'dining_table_id' => $target->id]);
        $this->assertDatabaseHas('dining_tables', ['id' => $this->table->id, 'occupancy' => 'cleaning']);
        $this->assertDatabaseHas('dining_tables', ['id' => $target->id, 'occupancy' => 'occupied', 'order_state' => 'pending']);
        $this->withToken($guest)->getJson('/api/guest/orders?include=table')->assertOk()
            ->assertJsonPath('table.name', $target->name)
            ->assertJsonPath('orders.0.id', $orderId);
        $this->postJson('/api/guest/orders', $order)->assertOk()->assertJsonPath('order.id', $orderId);
        $this->assertDatabaseCount('orders', 1);

        $this->app['auth']->forgetGuards();
        $this->withToken($staff)->postJson('/api/staff/tables/'.$this->table->id.'/available')->assertNoContent();
        $this->postJson('/api/staff/tables/'.$target->id.'/transfer', array_replace($transfer, [
            'destination_id' => $this->table->id, 'idempotency_key' => (string) Str::uuid(),
        ]))->assertNoContent();
        $this->postJson($route, $transfer)->assertNoContent();
        $this->assertDatabaseHas('table_sessions', ['id' => $opened['session_id'], 'dining_table_id' => $this->table->id]);
    }

    public function test_overdue_service_requests_escalate_once_and_preferences_are_personal(): void
    {
        $guest = $this->joinTable();
        $bill = $this->withToken($guest)->postJson('/api/guest/service', ['type' => 'bill'])->assertCreated()->json('id');
        $water = $this->postJson('/api/guest/service', ['type' => 'water'])->assertCreated()->json('id');
        $owner = $this->postJson('/api/login', ['email' => 'owner1@demo.test', 'password' => 'local-validation-only'])
            ->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($owner)->postJson('/api/staff/service/'.$water.'/complete')->assertNoContent();
        $this->artisan('service:escalate')->assertSuccessful();
        $this->assertDatabaseMissing('activity_notifications', ['type' => 'service.overdue']);
        $this->travel(6)->minutes();
        $this->artisan('service:escalate')->assertSuccessful();
        $this->artisan('service:escalate')->assertSuccessful();
        $this->assertDatabaseCount('activity_notifications', 3);
        $this->assertDatabaseHas('activity_notifications', ['type' => 'service.overdue', 'branch_id' => $this->table->branch_id]);
        $this->assertNotNull(ServiceRequest::query()->findOrFail($bill)->escalated_at);

        $path = '/api/staff/notifications';
        $this->postJson($path.'/preferences', ['muted' => ['service.overdue']])->assertUnprocessable();
        $this->postJson($path.'/preferences', ['muted' => ['service.requested']])->assertNoContent();
        $this->getJson($path)->assertOk()->assertJsonCount(1)->assertJsonPath('0.title', 'Bill request overdue');
        $this->postJson('/api/staff/team', [
            'name' => 'Waiter test', 'email' => 'service@example.test', 'password' => 'long-service-password', 'role' => 'waiter',
        ])->assertSuccessful();
        $this->app['auth']->forgetGuards();
        $waiter = $this->postJson('/api/login', ['email' => 'service@example.test', 'password' => 'long-service-password'])
            ->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($waiter)->getJson($path.'/preferences')->assertOk()->assertJsonPath('muted', []);
        $this->getJson($path)->assertOk()->assertJsonCount(2)->assertJsonMissing(['title' => 'Bill request overdue']);
    }

    public function test_pin_attempts_persist_across_requests_and_lock_the_session(): void
    {
        $opened = $this->openTable();
        $wrong = $opened['pin'] === '1000' ? '1001' : '1000';
        $path = '/api/menu/'.$this->table->public_id.'/join';
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson($path, ['pin' => $wrong])->assertUnprocessable();
        }
        $this->assertNotNull(TableSession::query()->findOrFail($opened['session_id'])->pin_locked_until);
        $this->postJson($path, ['pin' => $opened['pin']])->assertTooManyRequests();
    }

    public function test_existing_devices_cannot_order_after_session_expiry(): void
    {
        $token = $this->joinTable();
        $this->travel(48)->hours();
        $this->withToken($token)->postJson('/api/guest/orders', [
            'idempotency_key' => (string) Str::uuid(),
            'lines' => [['product_id' => $this->product->id, 'qty' => 1]],
        ])->assertUnauthorized();
        $this->assertDatabaseCount('orders', 0);
    }

    /** @return array{session_id: int, pin: string} */
    private function openTable(): array
    {
        $token = $this->postJson('/api/login', [
            'email' => 'owner1@demo.test',
            'password' => 'local-validation-only',
        ])->assertOk()->json('token');

        return $this->withToken($token)->postJson('/api/staff/tables/'.$this->table->id.'/open', ['guests' => 4])
            ->assertOk()->json();
    }

    private function joinTable(): string
    {
        $pin = $this->openTable()['pin'];

        return $this->postJson('/api/menu/'.$this->table->public_id.'/join', ['pin' => $pin])
            ->assertOk()->json('token');
    }
}
