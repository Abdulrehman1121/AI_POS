<?php

use App\Models\ActivityNotification;
use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\DiningTable;
use App\Models\Expense;
use App\Models\FeedbackEntry;
use App\Models\Floor;
use App\Models\Ingredient;
use App\Models\InventoryLocation;
use App\Models\InventoryMovement;
use App\Models\Invoice;
use App\Models\KitchenStation;
use App\Models\LedgerEntry;
use App\Models\MenuCategory;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PrinterDevice;
use App\Models\PrintJob;
use App\Models\Product;
use App\Models\ProductBranchPrice;
use App\Models\PurchaseOrder;
use App\Models\Reservation;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\ServiceRequest;
use App\Models\Supplier;
use App\Models\TableSession;
use App\Models\User;
use App\Models\WaitingEntry;
use App\Services\AuditLogger;
use App\Services\BillingService;
use App\Services\EdgeOrderArchive;
use App\Services\GroqAdvisor;
use App\Services\NotificationService;
use App\Services\OrderService;
use App\Services\PricingService;
use App\Services\PurchasingService;
use App\Services\ReceiptSpooler;
use App\Services\RestaurantExport;
use App\Services\SequenceService;
use App\Services\TableSessionService;
use App\Support\Money;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

Route::post('/login', function (Request $r) {
    $v = $r->validate(['email' => 'required|email', 'password' => 'required|string|max:255']);

    return DB::transaction(function () use ($v) {
        $u = User::where('email', $v['email'])->lockForUpdate()->first();
        abort_unless($u && $u->is_active && ! $u->two_factor_confirmed_at && Hash::check($v['password'], $u->password), 401, 'Invalid credentials or unsupported authentication mode.');
        abort_unless($u->restaurant_id && $u->branch_id, 403, 'Branch assignment required.');

        $restaurant = Restaurant::query()->whereKey($u->restaurant_id)->where('status', 'active')->firstOrFail();

        return [
            'token' => $u->createToken('terminal', ['*'], now()->addHours(8))->plainTextToken,
            'user' => $u,
            'permissions' => $u->permissionSlugs(),
            'restaurant' => $restaurant->only(['name', 'currency']),
        ];
    }, 3);
})->middleware('throttle:5,1');

$table = function (string $qr): DiningTable {
    $result = DiningTable::where('public_id', $qr)->where('qr_revoked', false)->firstOrFail();
    abort_unless(app(TableSessionService::class)->isTableActive($result), 404, 'This table is unavailable.');

    return $result;
};
Route::get('/menu/{qr}', function (string $qr, PricingService $pricing, GroqAdvisor $advisor) use ($table) {
    $diningTable = $table($qr);
    $restaurant = Restaurant::query()->findOrFail($diningTable->restaurant_id);

    return [
        'table' => $diningTable->only(['name', 'public_id']),
        'restaurant' => $restaurant->only(['name', 'currency']) + ['online_advisor' => $advisor->enabled('dining')],
        'products' => $pricing->menu($restaurant, (int) $diningTable->branch_id),
    ];
})->middleware('throttle:180,1,public-menu:');
Route::post('/menu/{qr}/join', function (Request $r, $qr) use ($table) {
    $v = $r->validate(['pin' => 'required|digits:4']);
    $j = app(TableSessionService::class)->join($table($qr), $v['pin']);

    return ['token' => $j['token']];
})->middleware('throttle:30,1,table-join:');
$guest = fn (Request $r) => app(TableSessionService::class)->authenticate((string) $r->bearerToken());
$lines = ['lines' => 'required|array|min:1|max:40', 'lines.*' => 'array:product_id,qty,note,expected_unit_price_minor,variation_id,modifier_ids', 'lines.*.product_id' => 'required|integer|min:1', 'lines.*.qty' => 'required|integer|min:1|max:50', 'lines.*.note' => 'nullable|string|max:500', 'lines.*.variation_id' => 'sometimes|integer|min:1', 'lines.*.modifier_ids' => 'sometimes|array|max:30', 'lines.*.modifier_ids.*' => 'integer|min:1', 'lines.*.expected_unit_price_minor' => 'sometimes|integer|min:0|max:4294967295', 'idempotency_key' => 'required|uuid'];
Route::post('/guest/orders', function (Request $r) use ($guest, $lines) {
    $g = $guest($r);
    $s = $g['session'];
    $v = $r->validate($lines);

    return app(OrderService::class)->place($v + ['restaurant_id' => $s->restaurant_id, 'branch_id' => $s->branch_id, 'channel' => 'qr'], null, $s, $g['device']->id);
})->middleware('throttle:120,1,guest-order-write:');
Route::get('/guest/orders', function (Request $r) use ($guest) {
    $context = $guest($r);
    $orders = Order::query()->where('table_session_id', $context['session']->id)->with('items.modifiers')->get();

    return $r->query('include') === 'table' ? [
        'orders' => $orders, 'table' => $context['table']->only(['name', 'public_id']),
    ] : $orders;
})->middleware('throttle:300,1,guest-order-read:');
Route::post('/guest/service', function (Request $request, NotificationService $notifications) use ($guest) {
    $session = $guest($request)['session'];
    $data = $request->validate(['type' => 'required|in:waiter,water,tissues,cutlery,bill,assistance']);

    return DB::transaction(function () use ($session, $data, $notifications) {
        $locked = TableSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
        abort_if($locked->status !== 'open' || $locked->expires_at?->isPast(), 401, 'This table session has expired.');
        $call = ServiceRequest::firstOrCreate($data + [
            'restaurant_id' => $locked->restaurant_id, 'branch_id' => $locked->branch_id,
            'dining_table_id' => $locked->dining_table_id, 'table_session_id' => $locked->id, 'status' => 'open',
        ]);
        if ($call->wasRecentlyCreated) {
            $table = DiningTable::query()->findOrFail($locked->dining_table_id);
            $notifications->send($locked->restaurant_id, $locked->branch_id, 'service.requested',
                ucfirst($call->type).' requested · '.$table->name, role: 'waiter', data: ['service_request_id' => $call->id]);
        }

        return $call;
    }, 3);
})->middleware('throttle:100,1,guest-service:');
Route::post('/guest/meal-advice', function (Request $request, PricingService $pricing, GroqAdvisor $advisor) use ($guest) {
    $session = $guest($request)['session'];
    $input = $request->validate(['diners' => 'required|integer|min:1|max:50', 'budget_minor' => 'required|integer|min:1|max:99999999']);
    abort_unless($advisor->enabled('dining'), 503, 'Online meal advice is unavailable.');
    $restaurant = Restaurant::query()->findOrFail($session->restaurant_id);
    $menu = collect($pricing->menu($restaurant, (int) $session->branch_id))
        ->filter(fn ($item) => in_array($item['category']?->service_role, ['main', 'combo'], true)
            && collect($item['modifier_groups'])->every(fn ($group) => $group['minimum'] === 0))
        ->take(80)->keyBy('id');
    $facts = $input + ['dishes' => $menu->map(fn ($item) => [
        'id' => $item['id'], 'price_minor' => $item['price_minor'], 'serves' => $item['serves'],
    ])->values()->all()];
    $result = $advisor->ask((int) $session->restaurant_id, 'dining',
        'Return JSON with lines, a list of distinct {id, qty}. Use the provided dishes only and cover at least diners within budget_minor. Return empty lines if impossible.', $facts);
    $validation = Validator::make($result ?? [], [
        'lines' => 'required|array|min:1|max:40', 'lines.*' => 'array:id,qty',
        'lines.*.id' => 'required|integer|distinct', 'lines.*.qty' => 'required|integer|min:1|max:50',
    ]);
    abort_if($validation->fails(), 503, 'Online meal advice was unavailable for this budget.');
    $cost = $servings = 0;
    foreach ($validation->validated()['lines'] as $line) {
        $dish = $menu->get($line['id']);
        abort_unless($dish, 503, 'The suggested meal needs an unavailable dish.');
        $cost += (int) $dish['price_minor'] * (int) $line['qty'];
        $servings += (int) $dish['serves'] * (int) $line['qty'];
    }
    abort_if($cost > $input['budget_minor'] || $servings < $input['diners'], 503, 'The suggested meal does not meet those limits.');

    return ['lines' => $validation->validated()['lines'], 'cost_minor' => $cost];
})->middleware('throttle:10,1,online-meal:');
Route::post('/guest/feedback', function (Request $request) use ($guest) {
    $session = $guest($request)['session'];
    $data = $request->validate(['overall' => 'required|integer|min:1|max:5', 'comments' => 'nullable|string|max:1000']);
    $entry = FeedbackEntry::query()->create($data + [
        'restaurant_id' => $session->restaurant_id,
        'branch_id' => $session->branch_id,
        'table_session_id' => $session->id,
        'anonymous' => true,
    ]);

    return response()->json(['id' => $entry->id], 201);
})->middleware('throttle:30,1,guest-feedback:');
Route::post('/edge-sync/orders', function (Request $request, EdgeOrderArchive $archive) {
    abort_unless(config('edge_sync.receive'), 404);
    $token = (string) config('edge_sync.token');
    abort_unless(strlen($token) >= 32 && hash_equals($token, (string) $request->bearerToken()), 401);
    $data = $request->validate([
        'source_id' => 'required|uuid',
        'events' => 'required|array|min:1|max:50',
        'events.*' => 'array:sequence,public_id,number,total_minor,channel',
        'events.*.sequence' => 'required|integer|min:1',
        'events.*.public_id' => 'required|uuid',
        'events.*.number' => 'required|string|max:64',
        'events.*.total_minor' => 'required|integer|min:0|max:4294967295',
        'events.*.channel' => 'required|in:qr,pos,takeaway,pickup,delivery,phone,online,walkin',
    ]);
    abort_unless(hash_equals((string) config('edge_sync.source_id'), $data['source_id']), 403);

    return ['accepted' => $archive->receive($data['source_id'], $data['events'])];
})->middleware('throttle:120,1,edge-sync:');

Route::middleware(['auth:sanctum', 'throttle:staff-workspace'])->group(function () use ($lines) {
    $staff = function (Request $r, string $permission) {
        $u = $r->user();
        abort_unless($u->is_active && $u->restaurant_id && $u->branch_id && $u->hasPermission($permission), 403);
        abort_unless(DB::table('branches')->where('id', $u->branch_id)->where('restaurant_id', $u->restaurant_id)->where('is_active', true)->exists(), 403);
        abort_unless(Restaurant::query()->whereKey($u->restaurant_id)->where('status', 'active')->exists(), 403);

        return $u;
    };
    $scope = fn ($class, $u) => $class::where('restaurant_id', $u->restaurant_id)->where('branch_id', $u->branch_id);
    Route::post('/logout', function (Request $r) {
        $r->user()->currentAccessToken()->delete();

        return response()->noContent();
    });
    Route::get('/staff/menu', function (Request $request, PricingService $pricing) use ($staff) {
        $user = $staff($request, 'orders.create');

        return $pricing->menu(Restaurant::query()->findOrFail($user->restaurant_id), (int) $user->branch_id);
    });
    require __DIR__.'/staff-menu-catalog.php';

    Route::get('/staff/menu-editor', function (Request $request) use ($staff) {
        $user = $staff($request, 'menu.manage');
        $overrides = ProductBranchPrice::query()->where('branch_id', $user->branch_id)->get()->keyBy('product_id');

        return Product::query()->where('restaurant_id', $user->restaurant_id)
            ->orderBy('name')->with(['translations', 'variations', 'modifierGroups' => fn ($groups) => $groups->withCount('products')->with('modifiers')])->get()->map(fn (Product $product) => [
                'id' => $product->id,
                'name' => $product->name,
                'category_id' => $product->category_id,
                'variations' => $product->variations->values(),
                'modifier_groups' => $product->modifierGroups->map(fn ($group) => [
                    'id' => $group->id, 'name' => $group->name,
                    'min_select' => $group->selection === 'required' ? max(1, (int) $group->min_select) : (int) $group->min_select,
                    'max_select' => (int) $group->max_select, 'products_count' => (int) $group->products_count,
                    'options' => $group->modifiers->sortBy('sort')->map(fn ($option) => $option->only(['id', 'name', 'price_delta_minor', 'is_active']))->values(),
                ])->values(),
                'price_minor' => $product->price_minor,
                'branch_price_minor' => $overrides->get($product->id)?->price_minor,
                'station_id' => $overrides->get($product->id)?->station_id,
                'branch_available' => $overrides->get($product->id)?->is_available ?? true,
                'translations' => $product->translations,
            ]);
    });
    Route::post('/staff/menu-editor', function (Request $request, AuditLogger $audit) use ($staff) {
        $user = $staff($request, 'menu.manage');
        $data = $request->validate([
            'name' => 'required|string|max:120', 'description' => 'nullable|string|max:1000',
            'price_minor' => 'required|integer|min:0|max:99999999', 'serves' => 'required|integer|min:1|max:100',
            'category_id' => 'sometimes|nullable|integer|min:1',
        ]);
        $slug = Str::slug($data['name']) ?: 'dish-'.Str::lower(Str::random(10));

        return DB::transaction(function () use ($user, $data, $slug, $audit) {
            Restaurant::query()->whereKey($user->restaurant_id)->lockForUpdate()->firstOrFail();
            abort_if(Product::withTrashed()->where('restaurant_id', $user->restaurant_id)->where('slug', $slug)->exists(), 409, 'A dish already uses this name.');
            $category = isset($data['category_id'])
                ? MenuCategory::query()->where('restaurant_id', $user->restaurant_id)->findOrFail($data['category_id'])
                : MenuCategory::query()->firstOrCreate(
                    ['restaurant_id' => $user->restaurant_id, 'slug' => 'mains'],
                    ['name' => 'Main menu', 'service_role' => 'main'],
                );
            $dish = Product::query()->create(array_replace($data, [
                'restaurant_id' => $user->restaurant_id, 'category_id' => $category->id,
                'public_id' => Str::uuid(), 'slug' => $slug,
            ]));
            $audit->log((int) $user->restaurant_id, $user->id, 'menu.dish_created', 'product', (int) $dish->id);

            return ['id' => $dish->id];
        }, 3);
    });
    Route::post('/staff/menu-editor/{id}', function (Request $request, int $id) use ($staff, $scope) {
        $user = $staff($request, 'menu.manage');
        $data = $request->validate([
            'branch_price_minor' => 'present|nullable|integer|min:0|max:99999999',
            'branch_available' => 'required|boolean',
            'category_id' => 'sometimes|nullable|integer|min:1',
            'station_id' => 'sometimes|nullable|integer|min:1',
            'translations' => 'sometimes|array:ur,ur-Latn',
            'translations.*' => 'required|array:name,description',
            'translations.*.name' => 'required|string|max:120',
            'translations.*.description' => 'nullable|string|max:1000',
        ]);
        if (isset($data['station_id'])) {
            $scope(KitchenStation::class, $user)->where('is_active', true)->findOrFail($data['station_id']);
        }
        DB::transaction(function () use ($id, $user, $data) {
            $product = Product::query()->where('restaurant_id', $user->restaurant_id)->lockForUpdate()->findOrFail($id);
            if (array_key_exists('category_id', $data)) {
                if ($data['category_id'] !== null) {
                    MenuCategory::query()->where('restaurant_id', $user->restaurant_id)->findOrFail($data['category_id']);
                }
                $product->update(['category_id' => $data['category_id']]);
            }
            $override = ['price_minor' => $data['branch_price_minor'], 'is_available' => $data['branch_available']];
            if (array_key_exists('station_id', $data)) {
                $override['station_id'] = $data['station_id'];
            }
            ProductBranchPrice::query()->updateOrCreate(['product_id' => $product->id, 'branch_id' => $user->branch_id], $override);
            foreach ($data['translations'] ?? [] as $locale => $translation) {
                $product->translations()->updateOrCreate(['locale' => $locale], $translation);
            }
        });

        return response()->noContent();
    });
    Route::get('/staff/tables', function (Request $r) use ($staff, $scope) {
        return $scope(DiningTable::class, $staff($r, 'tables.session'))->addSelect([
            'active_session_id' => TableSession::query()->select('id')->whereColumn('dining_table_id', 'dining_tables.id')
                ->where('status', 'open')->latest('id')->limit(1),
        ])->get();
    });
    Route::post('/staff/tables/{id}/open', function (Request $r, $id) use ($staff, $scope) {
        $u = $staff($r, 'tables.session');
        $v = $r->validate(['guests' => 'required|integer|min:1|max:100']);
        $j = app(TableSessionService::class)->open($scope(DiningTable::class, $u)->findOrFail($id), $u->id, $v['guests'], true);

        return ['session_id' => $j['session']->id, 'pin' => $j['pin']];
    });
    Route::post('/staff/tables/{id}/transfer', function (Request $request, int $id, TableSessionService $sessions) use ($staff, $scope) {
        $user = $staff($request, 'tables.session');
        $data = $request->validate([
            'destination_id' => 'required|integer|min:1', 'session_id' => 'required|integer|min:1',
            'idempotency_key' => 'required|uuid',
        ]);
        abort_if((int) $data['destination_id'] === $id, 422, 'Choose a different table.');
        $source = $scope(DiningTable::class, $user)->findOrFail($id);
        $destination = $scope(DiningTable::class, $user)->findOrFail($data['destination_id']);
        $session = $scope(TableSession::class, $user)->findOrFail($data['session_id']);
        $sessions->transfer($session, $source, $destination, (int) $user->id, strtolower($data['idempotency_key']));

        return response()->noContent();
    });
    Route::post('/staff/tables/{id}/close', function (Request $request, int $id, TableSessionService $sessions) use ($staff, $scope) {
        $user = $staff($request, 'tables.session');
        $table = $scope(DiningTable::class, $user)->findOrFail($id);
        $session = $table->sessions()->where('status', 'open')->firstOrFail();
        $sessions->close($session, $user->id, expectedTable: $id);

        return response()->noContent();
    });
    Route::post('/staff/tables/{id}/renew-access', function (Request $request, int $id, TableSessionService $sessions) use ($staff, $scope) {
        $user = $staff($request, 'tables.session');
        $table = $scope(DiningTable::class, $user)->findOrFail($id);

        return ['pin' => $sessions->renewAccess($table, (int) $user->id)];
    });
    Route::post('/staff/tables/{id}/available', function (Request $request, int $id, TableSessionService $sessions) use ($staff, $scope) {
        $user = $staff($request, 'tables.session');
        $sessions->markAvailable($scope(DiningTable::class, $user)->findOrFail($id));

        return response()->noContent();
    });
    Route::get('/staff/tables/{id}/qr', function (Request $request, int $id) use ($staff, $scope) {
        $table = $scope(DiningTable::class, $staff($request, 'tables.session'))->where('qr_revoked', false)->findOrFail($id);
        $url = rtrim((string) config('app.url'), '/').'/?'.http_build_query(['table' => $table->public_id]);
        $qr = (new SvgWriter)->write(new QrCode($url, size: 360, margin: 16));

        return ['image' => $qr->getDataUri(), 'url' => $url];
    });
    Route::get('/staff/orders', fn (Request $r) => $scope(Order::class, $staff($r, 'orders.view'))->with(['items.modifiers', 'table:id,name', 'invoices' => fn ($query) => $query->where('status', '!=', 'void')])
        ->latest()->limit(100)->get());
    Route::post('/staff/orders', function (Request $request, OrderService $orders) use ($staff, $lines) {
        $user = $staff($request, 'orders.create');
        $checkout = $request->validate($lines + [
            'coupon' => 'nullable|alpha_dash:ascii|max:32', 'customer_public_id' => 'sometimes|uuid', 'fulfillment' => 'sometimes|array:channel,name,phone,address,zone_id,expected_fee_minor',
            'fulfillment.channel' => 'required_with:fulfillment|in:pickup,delivery',
            'fulfillment.name' => 'required_with:fulfillment|string|max:120',
            'fulfillment.phone' => 'nullable|required_if:fulfillment.channel,delivery|string|max:32',
            'fulfillment.address' => 'nullable|required_if:fulfillment.channel,delivery|string|max:250',
            'fulfillment.zone_id' => 'required_if:fulfillment.channel,delivery|integer|min:1',
            'fulfillment.expected_fee_minor' => 'required_if:fulfillment.channel,delivery|integer|min:0',
        ]);
        $details = $checkout['fulfillment'] ?? null;
        $channel = $details['channel'] ?? 'pos';
        if ($channel === 'delivery') {
            $staff($request, 'delivery.manage');
        }
        if ($details) {
            unset($details['channel']);
            ksort($details);
        }

        $result = $orders->place($checkout + [
            'restaurant_id' => $user->restaurant_id, 'branch_id' => $user->branch_id, 'channel' => $channel, 'fulfillment_details' => $details,
        ], $user);
        if ($channel === 'pickup') {
            $result['order']->makeVisible('pickup_token');
        }

        return $result;
    });
    Route::post('/staff/orders/{id}/transition', function (Request $r, $id) use ($staff, $scope) {
        $v = $r->validate([
            'status' => 'required|in:accepted,preparing,ready,served,cancelled',
            'item_ids' => 'sometimes|array', 'item_ids.*' => 'integer',
            'restore_reason' => 'sometimes|required|string|max:250|prohibited_unless:status,cancelled',
        ]);
        $u = $staff($r, match ($v['status']) {
            'served' => 'orders.serve','cancelled' => 'orders.cancel',default => 'kitchen.update'
        });

        $order = $scope(Order::class, $u)->findOrFail($id);
        abort_if($v['status'] === 'served' && in_array($order->channel, ['pickup', 'delivery'], true), 422, 'Confirm this handover in Dispatch.');

        $restoring = isset($v['restore_reason']);
        if ($restoring) {
            $staff($r, 'inventory.manage');
            abort_if(! empty($v['item_ids']), 422, 'Cancel the full order to return unused stock.');
        }

        return app(OrderService::class)->transition($order, $v['status'], $v['item_ids'] ?? [], $u,
            restoreStock: $restoring, restoreReason: $v['restore_reason'] ?? null);
    });
    Route::post('/staff/orders/{id}/invoice', function (Request $r, $id) use ($staff, $scope) {
        $u = $staff($r, 'payments.record');

        return app(BillingService::class)->openForOrder($scope(Order::class, $u)->findOrFail($id), $u);
    });
    Route::get('/staff/invoices/{id}', function (Request $request, int $id) use ($staff, $scope) {
        return $scope(Invoice::class, $staff($request, 'payments.record'))->with(['lines', 'payments' => fn ($query) => $query->withSum('refunds as refunded_minor', 'amount_minor')])->findOrFail($id);
    });
    Route::post('/staff/orders/{id}/split', function (Request $request, int $id, BillingService $billing) use ($staff, $scope) {
        $user = $staff($request, 'payments.record');
        $data = $request->validate(['guests' => 'required|integer|min:2|max:12']);
        $order = $scope(Order::class, $user)->findOrFail($id);
        $parts = array_map(fn (int $guest) => ['label' => 'Guest '.$guest], range(1, (int) $data['guests']));

        return $billing->split($order, 'by_person', $parts, $user);
    });
    Route::post('/staff/orders/{id}/void-bill', function (Request $request, int $id, BillingService $billing) use ($staff, $scope) {
        $user = $staff($request, 'payments.refund');
        $data = $request->validate(['reason' => 'required|string|max:255']);
        $billing->voidBill($scope(Order::class, $user)->findOrFail($id), $user, $data['reason']);

        return response()->noContent();
    });
    Route::post('/staff/payments/{id}/discard', function (Request $request, int $id, BillingService $billing) use ($staff, $scope) {
        $user = $staff($request, 'payments.verify');
        $data = $request->validate(['reason' => 'required|string|max:255']);

        return $billing->discardPendingPayment($scope(Payment::class, $user)->findOrFail($id), $user, $data['reason']);
    });
    Route::post('/staff/payments/{id}/refund', function (Request $request, int $id, BillingService $billing) use ($staff, $scope) {
        $user = $staff($request, 'payments.refund');
        $data = $request->validate([
            'amount_minor' => 'required|integer|min:1|max:99999999',
            'reason' => 'required|string|max:255',
            'idempotency_key' => 'required|uuid',
        ]);

        return $billing->refund($scope(Payment::class, $user)->findOrFail($id), $data + ['financial_only' => true], $user);
    });
    Route::get('/staff/floor-plan', function (Request $request) use ($staff, $scope) {
        $user = $staff($request, 'tables.manage');

        return [
            'floors' => $scope(Floor::class, $user)->orderBy('sort')->get(['id', 'name']),
            'tables' => $scope(DiningTable::class, $user)->orderBy('number')->get(),
        ];
    });
    Route::post('/staff/floor-plan/floors', function (Request $request) use ($staff) {
        $user = $staff($request, 'tables.manage');
        $data = $request->validate(['name' => 'required|string|max:120']);

        return Floor::query()->firstOrCreate($data + ['restaurant_id' => $user->restaurant_id, 'branch_id' => $user->branch_id]);
    });
    Route::post('/staff/floor-plan/tables/{id?}', function (Request $request, ?int $id = null) use ($staff, $scope) {
        $user = $staff($request, 'tables.manage');
        $data = $request->validate([
            'name' => 'required|string|max:120', 'number' => 'required|string|max:16',
            'floor_id' => 'required|integer|min:1', 'capacity' => 'required|integer|min:1|max:100',
            'shape' => 'required|in:rect,round',
            'pos_x' => 'required|integer|min:0|max:4000', 'pos_y' => 'required|integer|min:0|max:4000',
        ]);
        $scope(Floor::class, $user)->findOrFail($data['floor_id']);

        return DB::transaction(function () use ($scope, $user, $id, $data) {
            $query = $scope(DiningTable::class, $user);
            $duplicate = (clone $query)->where('number', $data['number']);
            if ($id !== null) {
                $duplicate->whereKeyNot($id);
            }
            abort_if($duplicate->exists(), 422, 'A table already uses this number.');
            if ($id === null) {
                return DiningTable::query()->create($data + [
                    'restaurant_id' => $user->restaurant_id, 'branch_id' => $user->branch_id,
                    'public_id' => Str::random(48),
                ]);
            }
            $table = $query->lockForUpdate()->findOrFail($id);
            abort_if(Reservation::query()->where('dining_table_id', $id)->where('status', 'booked')
                ->where('ends_at', '>', now())->where('party_size', '>', $data['capacity'])->exists(),
                422, 'An upcoming reservation needs the current table capacity.');
            $table->update($data);

            return $table;
        }, 3);
    });
    Route::post('/staff/floor-plan/tables/{id}/position', function (Request $request, int $id) use ($staff, $scope) {
        $user = $staff($request, 'tables.manage');
        $data = $request->validate([
            'floor_id' => 'required|integer|min:1',
            'pos_x' => 'required|integer|min:0|max:4000', 'pos_y' => 'required|integer|min:0|max:4000',
            'previous_x' => 'required|integer|min:0|max:4000', 'previous_y' => 'required|integer|min:0|max:4000',
        ]);

        return DB::transaction(function () use ($scope, $user, $id, $data) {
            $table = $scope(DiningTable::class, $user)->lockForUpdate()->findOrFail($id);
            abort_if((int) $table->floor_id !== (int) $data['floor_id'], 409, 'The table has moved floors. Refresh the floor plan.');
            if ((int) $table->pos_x === (int) $data['pos_x'] && (int) $table->pos_y === (int) $data['pos_y']) {
                return $table;
            }
            abort_if((int) $table->pos_x !== (int) $data['previous_x'] || (int) $table->pos_y !== (int) $data['previous_y'],
                409, 'The table position has changed. Refresh the floor plan.');
            $table->update(collect($data)->only(['pos_x', 'pos_y'])->all());

            return $table;
        }, 3);
    });
    Route::get('/staff/reservations', function (Request $request) use ($staff, $scope) {
        $user = $staff($request, 'reservations.manage');

        return [
            'reservations' => $scope(Reservation::class, $user)->where('ends_at', '>', now()->subDay())->orderBy('starts_at')->limit(100)->get(),
            'tables' => $scope(DiningTable::class, $user)->where('occupancy', '!=', 'out_of_service')->orderBy('number')->get(['id', 'name', 'capacity']),
            'timezone' => Restaurant::query()->findOrFail($user->restaurant_id)->timezone,
        ];
    });
    Route::post('/staff/reservations', function (Request $request) use ($staff, $scope) {
        $user = $staff($request, 'reservations.manage');
        $data = $request->validate([
            'guest_name' => 'required|string|max:120', 'party_size' => 'required|integer|min:1|max:100',
            'dining_table_id' => 'required|integer|min:1',
            'starts_at' => 'required|date_format:Y-m-d\TH:i', 'ends_at' => 'required|date_format:Y-m-d\TH:i|after:starts_at',
        ]);
        $timezone = Restaurant::query()->findOrFail($user->restaurant_id)->timezone;
        $data['starts_at'] = Carbon::parse($data['starts_at'], $timezone)->setTimezone(config('app.timezone'));
        $data['ends_at'] = Carbon::parse($data['ends_at'], $timezone)->setTimezone(config('app.timezone'));
        abort_if($data['ends_at']->isPast(), 422, 'Choose a reservation period that has not ended.');

        return DB::transaction(function () use ($scope, $user, $data) {
            $table = $scope(DiningTable::class, $user)->lockForUpdate()->findOrFail($data['dining_table_id']);
            abort_if($table->capacity < $data['party_size'] || $table->occupancy === 'out_of_service', 422, 'Choose a suitable table.');
            $bookings = $scope(Reservation::class, $user)->where('dining_table_id', $table->id)->where('status', 'booked');
            $existing = (clone $bookings)->where('starts_at', $data['starts_at'])->where('ends_at', $data['ends_at'])
                ->where('guest_name', $data['guest_name'])->where('party_size', $data['party_size'])->first();
            if ($existing) {
                return $existing;
            }
            abort_if($bookings->where('starts_at', '<', $data['ends_at'])->where('ends_at', '>', $data['starts_at'])->exists(),
                409, 'This table is already booked during that period.');

            return Reservation::query()->create($data + ['restaurant_id' => $user->restaurant_id, 'branch_id' => $user->branch_id]);
        }, 3);
    });
    Route::post('/staff/reservations/{id}/cancel', function (Request $request, int $id) use ($staff, $scope) {
        $user = $staff($request, 'reservations.manage');
        $booking = $scope(Reservation::class, $user)->findOrFail($id);
        abort_if($booking->status !== 'cancelled' && ! $scope(Reservation::class, $user)
            ->whereKey($id)->where('status', 'booked')->update(['status' => 'cancelled']), 409, 'Only a booking can be cancelled.');

        return response()->noContent();
    });
    Route::post('/staff/reservations/{id}/seat', function (Request $request, int $id, TableSessionService $sessions) use ($staff, $scope) {
        $user = $staff($request, 'reservations.manage');
        $staff($request, 'tables.session');

        return DB::transaction(function () use ($scope, $user, $id, $sessions) {
            $booking = $scope(Reservation::class, $user)->findOrFail($id);
            $table = $scope(DiningTable::class, $user)->lockForUpdate()->findOrFail($booking->dining_table_id);
            $booking = $scope(Reservation::class, $user)->lockForUpdate()->findOrFail($id);
            abort_unless($booking->status === 'booked' && $booking->starts_at->lte(now()->addMinutes(15)) && $booking->ends_at->isFuture(),
                422, 'This booking is outside its seating window.');
            $opened = $sessions->open($table, $user->id, (int) $booking->party_size, true, (int) $booking->id);
            $booking->update(['status' => 'seated']);

            return ['session_id' => $opened['session']->id, 'pin' => $opened['pin']];
        }, 3);
    });
    Route::get('/staff/waitlist', function (Request $request) use ($staff, $scope) {
        return $scope(WaitingEntry::class, $staff($request, 'waitlist.manage'))
            ->where('status', 'waiting')->orderBy('id')->get();
    });
    Route::post('/staff/waitlist', function (Request $request, SequenceService $sequences) use ($staff) {
        $user = $staff($request, 'waitlist.manage');
        $data = $request->validate(['guest_name' => 'required|string|max:120', 'adults' => 'required|integer|min:1|max:100']);
        $sequences->ensure($user->branch_id, 'waitlist');

        return DB::transaction(fn () => WaitingEntry::query()->create($data + [
            'restaurant_id' => $user->restaurant_id,
            'branch_id' => $user->branch_id,
            'public_id' => (string) Str::uuid(),
            'queue_number' => 'Q-'.str_pad((string) $sequences->next($user->branch_id, 'waitlist'), 5, '0', STR_PAD_LEFT),
        ]));
    });
    Route::post('/staff/waitlist/{id}/seat', function (Request $request, int $id, TableSessionService $sessions) use ($staff, $scope) {
        $user = $staff($request, 'waitlist.manage');
        $staff($request, 'tables.session');
        $data = $request->validate(['table_id' => 'required|integer|min:1']);

        return DB::transaction(function () use ($scope, $user, $id, $data, $sessions) {
            $entry = $scope(WaitingEntry::class, $user)->where('status', 'waiting')->lockForUpdate()->findOrFail($id);
            $table = $scope(DiningTable::class, $user)->lockForUpdate()->findOrFail($data['table_id']);
            $party = (int) $entry->adults + (int) $entry->children;
            abort_unless($table->occupancy === 'available' && $table->capacity >= $party, 422, 'Choose an available table with enough seats.');
            $opened = $sessions->open($table, $user->id, $party, true);
            $entry->update(['status' => 'seated', 'dining_table_id' => $table->id, 'seated_at' => now()]);

            return ['session_id' => $opened['session']->id, 'pin' => $opened['pin']];
        });
    });
    Route::post('/staff/waitlist/{id}/remove', function (Request $request, int $id) use ($staff, $scope) {
        $entry = $scope(WaitingEntry::class, $staff($request, 'waitlist.manage'))->where('status', 'waiting')->whereKey($id);
        abort_unless($entry->update(['status' => 'cancelled']), 404);

        return response()->noContent();
    });
    $businessDay = function (User $user, ?string $day = null): Carbon {
        $timezone = Restaurant::query()->whereKey($user->restaurant_id)->value('timezone') ?: 'UTC';

        return Carbon::parse($day ?? 'today', $timezone)->startOfDay();
    };
    require __DIR__.'/staff-kitchen-report.php';

    $salesFigures = function (User $user, ?string $day = null) use ($scope, $businessDay): array {
        $date = $businessDay($user, $day);
        $from = $date->copy()->setTimezone(config('app.timezone'));
        $until = $date->copy()->addDay()->setTimezone(config('app.timezone'));

        $total = $scope(LedgerEntry::class, $user)
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $until)
            ->whereIn('account', ['revenue', 'tax', 'service', 'delivery'])
            ->selectRaw("account, SUM(CASE WHEN direction = 'credit' THEN CAST(amount_minor AS SIGNED INTEGER) ELSE -CAST(amount_minor AS SIGNED INTEGER) END) AS balance")
            ->groupBy('account')->pluck('balance', 'account');

        $collected = $scope(Payment::class, $user)->where('status', 'verified')
            ->where('verified_at', '>=', $from)->where('verified_at', '<', $until);

        $stock = $scope(InventoryMovement::class, $user)->whereIn('kind', ['consumption', 'restoration'])
            ->where('created_at', '>=', $from)->where('created_at', '<', $until);

        return [
            'date' => $date->toDateString(), 'timezone' => $date->getTimezone()->getName(),
            'recorded_recipe_cost_minor' => (int) (clone $stock)->sum('cost_minor'),
            'movements_without_cost' => $stock->whereNull('cost_minor')->count(),
            'approved_expenses_minor' => (int) $scope(Expense::class, $user)->where('status', 'approved')
                ->whereDate('spent_on', $date->toDateString())->sum('amount_minor'),
            'net_sales_minor' => (int) $total->get('revenue'),
            'tax_minor' => (int) $total->get('tax'),
            'service_minor' => (int) $total->get('service'),
            'delivery_minor' => (int) $total->get('delivery'),
            'verified_payments_minor' => (int) (clone $collected)->sum('amount_minor'),
            'verified_payment_count' => $collected->count(),
        ];
    };
    Route::get('/staff/reports/sales', function (Request $request, GroqAdvisor $advisor) use ($staff, $salesFigures) {
        $user = $staff($request, 'reports.view');
        $data = $request->validate(['date' => 'sometimes|date_format:Y-m-d']);

        return $salesFigures($user, $data['date'] ?? null) + ['online_advisor' => $advisor->enabled('business') && $user->hasPermission('insights.view')];
    });
    Route::get('/staff/reports/restaurant-export', function (Request $request, RestaurantExport $export, AuditLogger $audit) use ($staff) {
        $user = $staff($request, 'backups.manage');
        $restaurant = Restaurant::query()->findOrFail($user->restaurant_id);
        $audit->log((int) $restaurant->id, $user->id, 'restaurant.export_requested', 'restaurant', (int) $restaurant->id);

        return $export->download($restaurant);
    })->middleware('throttle:3,1,restaurant-export:');
    Route::get('/staff/reports/ledger.csv', function (Request $request) use ($staff, $scope, $businessDay) {
        $user = $staff($request, 'reports.view');
        $data = $request->validate(['date' => 'required|date_format:Y-m-d']);
        $date = $businessDay($user, $data['date']);
        $timezone = $date->getTimezone();
        $from = $date->copy()->setTimezone(config('app.timezone'));
        $until = $date->copy()->addDay()->setTimezone(config('app.timezone'));
        $entries = $scope(LedgerEntry::class, $user)->where('created_at', '>=', $from)->where('created_at', '<', $until)
            ->select(['id', 'created_at', 'invoice_id', 'payment_id', 'refund_id', 'expense_id', 'account', 'direction', 'amount_minor']);
        $entries->where('id', '<=', $entries->max('id') ?? 0);

        return response()->streamDownload(function () use ($entries, $timezone) {
            $output = fopen('php://output', 'w');
            fputcsv($output, ['entry_id', 'posted_at', 'invoice_id', 'payment_id', 'refund_id', 'expense_id', 'account', 'direction', 'amount_minor'], ',', '"', '');
            foreach ($entries->lazyById(500) as $entry) {
                fputcsv($output, [
                    $entry->id, $entry->created_at->copy()->setTimezone($timezone)->toIso8601String(),
                    $entry->invoice_id, $entry->payment_id, $entry->refund_id, $entry->expense_id,
                    $entry->account, $entry->direction, $entry->amount_minor,
                ], ',', '"', '');
            }
            fclose($output);
        }, 'branch-ledger-'.$date->toDateString().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8', 'Cache-Control' => 'no-store']);
    })->middleware('throttle:12,1,ledger-export:');
    Route::post('/staff/reports/advice', function (Request $request, GroqAdvisor $advisor) use ($staff, $salesFigures) {
        $user = $staff($request, 'reports.view');
        $data = $request->validate(['date' => 'sometimes|date_format:Y-m-d', 'online' => 'required|boolean']);
        $figures = $salesFigures($user, $data['date'] ?? null);
        $currency = Restaurant::query()->whereKey($user->restaurant_id)->value('currency');
        if ($data['online']) {
            $staff($request, 'insights.view');
            $reply = $advisor->ask((int) $user->restaurant_id, 'business',
                'Return JSON with one summary string under 500 characters. Summarize these figures, labeled in minor currency units. Do not infer profit, forecasts or missing numbers.', $figures + ['currency' => $currency]);
            if (is_string($reply['summary'] ?? null) && trim($reply['summary']) !== '') {
                return ['source' => 'groq', 'summary' => Str::limit($reply['summary'], 500)];
            }
        }

        $net = Money::format($figures['net_sales_minor'], $currency);
        $expenses = Money::format($figures['approved_expenses_minor'], $currency);

        return [
            'source' => 'local',
            'summary' => sprintf('%s recorded %s in net sales across %d verified payments and %s in approved expenses. Recipe stock costs cover recorded movements only.',
                $figures['date'], $net, $figures['verified_payment_count'], $expenses),
        ];
    })->middleware('throttle:10,1,online-sales-advice:');
    Route::get('/staff/inventory/balances', function (Request $request) use ($staff) {
        $user = $staff($request, 'inventory.manage');

        return DB::table('inventory_balances as balances')
            ->join('inventory_locations as locations', 'locations.id', '=', 'balances.location_id')
            ->join('ingredients', 'ingredients.id', '=', 'balances.ingredient_id')
            ->join('units', 'units.id', '=', 'ingredients.unit_id')
            ->where('balances.restaurant_id', $user->restaurant_id)
            ->where('locations.restaurant_id', $user->restaurant_id)
            ->where('ingredients.restaurant_id', $user->restaurant_id)
            ->where('locations.branch_id', $user->branch_id)
            ->select('balances.id', 'locations.name as location', 'ingredients.name as ingredient',
                'ingredients.reorder_level', 'units.code as unit', 'balances.quantity_base')
            ->orderBy('ingredients.name')->orderBy('locations.name')->get();
    });
    require __DIR__.'/staff-stock.php';

    $operationalRoles = ['cashier', 'waiter', 'receptionist', 'chef', 'kitchen_staff', 'inventory_manager',
        'purchasing_manager', 'accountant', 'delivery_staff', 'cleaning_staff', 'marketing_manager'];
    $branchStaff = fn (User $user) => $scope(User::class, $user)
        ->whereHas('role', fn ($query) => $query->where('is_system', true)->whereNull('restaurant_id')->whereIn('slug', $operationalRoles));

    Route::get('/staff/team', function (Request $request) use ($staff, $branchStaff, $operationalRoles) {
        $user = $staff($request, 'staff.manage');

        return [
            'members' => $branchStaff($user)->with('role:id,name,slug')->orderBy('name')->get(['id', 'name', 'email', 'role_id', 'is_active']),
            'roles' => Role::query()->where('is_system', true)->whereNull('restaurant_id')->whereIn('slug', $operationalRoles)
                ->orderBy('name')->get(['name', 'slug']),
        ];
    });
    $passwordRules = ['required', 'string', 'min:12', function ($attribute, $value, $fail) {
        if (strlen($value) > 72 || str_contains($value, "\0")) {
            $fail('Use a password of no more than 72 bytes and no null bytes.');
        }
    }];
    Route::post('/staff/team', function (Request $request, AuditLogger $audit) use ($staff, $operationalRoles, $passwordRules) {
        $user = $staff($request, 'staff.manage');
        $request->merge(['email' => Str::lower(trim((string) $request->input('email')))]);
        $data = $request->validate([
            'name' => 'required|string|max:120', 'email' => 'required|email|max:255|unique:users,email',
            'password' => $passwordRules, 'role' => 'required|string|in:'.implode(',', $operationalRoles),
        ]);
        $role = Role::query()->where('is_system', true)->whereNull('restaurant_id')->where('slug', $data['role'])->firstOrFail();

        return DB::transaction(function () use ($user, $data, $role, $audit) {
            $member = User::query()->create([
                'restaurant_id' => $user->restaurant_id, 'branch_id' => $user->branch_id, 'role_id' => $role->id,
                'name' => $data['name'], 'email' => $data['email'], 'password' => $data['password'], 'public_id' => Str::uuid(),
            ]);
            $audit->log((int) $user->restaurant_id, $user->id, 'staff.created', 'user', (int) $member->id);

            return ['id' => $member->id];
        });
    });
    Route::post('/staff/team/{id}/access', function (Request $request, int $id, AuditLogger $audit) use ($staff, $branchStaff) {
        $user = $staff($request, 'staff.manage');
        $data = $request->validate(['active' => 'required|boolean']);
        DB::transaction(function () use ($user, $id, $data, $branchStaff, $audit) {
            $member = $branchStaff($user)->lockForUpdate()->findOrFail($id);
            if (! $data['active']) {
                abort_if(CashSession::query()->where('user_id', $member->id)->where('status', 'open')->exists(),
                    422, 'Close this employee’s register before revoking access.');
                $member->tokens()->delete();
            }
            if ((bool) $data['active'] !== $member->is_active) {
                $member->update(['is_active' => $data['active']]);
                $audit->log((int) $user->restaurant_id, $user->id, 'staff.access_updated', 'user', (int) $member->id, ['active' => $member->is_active]);
            }
        }, 3);

        return response()->noContent();
    });
    Route::post('/staff/team/{id}/password', function (Request $request, int $id, AuditLogger $audit) use ($staff, $branchStaff, $passwordRules) {
        $user = $staff($request, 'staff.manage');
        $data = $request->validate(['password' => $passwordRules]);
        DB::transaction(function () use ($user, $id, $data, $branchStaff, $audit) {
            $member = $branchStaff($user)->lockForUpdate()->findOrFail($id);
            $member->update(['password' => $data['password']]);
            $member->tokens()->delete();
            $audit->log((int) $user->restaurant_id, $user->id, 'staff.password_reset', 'user', (int) $member->id);
        }, 3);

        return response()->noContent();
    });
    Route::get('/staff/purchases', function (Request $request) use ($staff, $scope, $businessDay) {
        $permission = $request->user()->hasPermission('purchases.manage') ? 'purchases.manage' : 'expenses.approve';
        $user = $staff($request, $permission);
        $canRecordPayments = $user->hasPermission('expenses.approve');
        $orders = $scope(PurchaseOrder::class, $user)
            ->with(['items' => fn ($query) => $query->withReceivedQuantity()])
            ->withSum('supplierPayments as paid_minor', 'amount_minor');
        if ($canRecordPayments) {
            $orders->with(['supplierPayments' => fn ($query) => $query->latest('id')->limit(10)]);
        }

        return [
            'orders' => $orders->latest('id')->limit(100)->get(),
            'business_date' => $businessDay($user)->toDateString(),
            'suppliers' => Supplier::query()->where('restaurant_id', $user->restaurant_id)->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'ingredients' => Ingredient::query()->where('restaurant_id', $user->restaurant_id)->orderBy('name')->get(['id', 'name']),
            'locations' => $scope(InventoryLocation::class, $user)->orderBy('name')->get(['id', 'name']),
        ];
    });
    Route::post('/staff/suppliers', function (Request $request) use ($staff) {
        $user = $staff($request, 'purchases.manage');
        $data = $request->validate(['name' => 'required|string|max:120']);

        return Supplier::query()->firstOrCreate(['restaurant_id' => $user->restaurant_id, 'name' => $data['name']]);
    });
    Route::post('/staff/purchases', function (Request $request, PurchasingService $purchasing) use ($staff) {
        $user = $staff($request, 'purchases.manage');
        $data = $request->validate([
            'supplier_id' => 'required|integer|min:1', 'idempotency_key' => 'required|uuid',
            'lines' => 'required|array|min:1|max:30', 'lines.*' => 'array:ingredient_id,quantity_base,unit_cost_minor',
            'lines.*.ingredient_id' => 'required|integer|min:1|distinct',
            'lines.*.quantity_base' => 'required|integer|min:1|max:1000000',
            'lines.*.unit_cost_minor' => 'required|integer|min:0|max:1000000',
        ]);

        return $purchasing->create($user, $data);
    });
    Route::post('/staff/purchases/{id}/approve', function (Request $request, int $id, PurchasingService $purchasing) use ($staff, $scope) {
        $user = $staff($request, 'purchases.manage');

        return $purchasing->approve($scope(PurchaseOrder::class, $user)->findOrFail($id), $user);
    });
    Route::post('/staff/purchases/{id}/receive', function (Request $request, int $id, PurchasingService $purchasing) use ($staff, $scope) {
        $user = $staff($request, 'purchases.manage');
        $data = $request->validate([
            'location_id' => 'required|integer|min:1', 'expires_on' => 'nullable|date_format:Y-m-d',
            'idempotency_key' => 'required_with:lines|uuid',
            'lines' => 'sometimes|required|array|list|min:1|max:30', 'lines.*' => 'array:ingredient_id,quantity_base',
            'lines.*.ingredient_id' => 'required|integer|min:1|distinct',
            'lines.*.quantity_base' => 'required|integer|min:1|max:1000000',
        ]);

        return $purchasing->receive($scope(PurchaseOrder::class, $user)->findOrFail($id), $user, $data);
    });
    Route::post('/staff/purchases/{id}/payments', function (Request $request, int $id, PurchasingService $purchasing) use ($staff, $scope, $businessDay) {
        $user = $staff($request, 'expenses.approve');
        $order = $scope(PurchaseOrder::class, $user)->findOrFail($id);
        $data = $request->validate([
            'amount_minor' => 'required|integer|min:1|max:4294967295', 'method' => 'required|in:bank,raast,cheque,cash_external',
            'reference' => 'nullable|required_unless:method,cash_external|string|max:64',
            'paid_on' => 'required|date_format:Y-m-d|before_or_equal:'.$businessDay($user)->toDateString(),
            'idempotency_key' => 'required|uuid',
        ]);
        $data['paid_on'] = $businessDay($user, $data['paid_on'])->setTimezone(config('app.timezone'))->toDateTimeString();

        return $purchasing->recordPayment($order, $user, $data);
    });
    Route::get('/staff/feedback', function (Request $request) use ($staff, $scope) {
        return $scope(FeedbackEntry::class, $staff($request, 'feedback.manage'))
            ->select('id', 'overall', 'comments', 'created_at')->latest()->limit(100)->get();
    });
    Route::get('/staff/registers', function (Request $request) use ($staff, $scope) {
        $user = $staff($request, $request->user()->hasPermission('payments.record') ? 'payments.record' : 'registers.review');
        $reviews = $user->hasPermission('registers.review')
            ? $scope(CashSession::class, $user)->where('status', 'closed')->where('variance_minor', '!=', 0)
                ->whereNull('variance_reviewed_at')->where('user_id', '!=', $user->id)
                ->latest('closed_at')->limit(100)->get(['id', 'cash_register_id', 'expected_minor', 'actual_minor', 'variance_minor', 'notes', 'closed_at'])
            : [];

        return [
            'registers' => $scope(CashRegister::class, $user)->where('is_active', true)->get(),
            'sessions' => $scope(CashSession::class, $user)->where('user_id', $user->id)->latest('id')->limit(20)->get(),
            'reviews' => $reviews,
        ];
    });
    Route::post('/staff/registers/{id}/open', function (Request $request, int $id, BillingService $billing) use ($staff) {
        $user = $staff($request, 'payments.record');
        $data = $request->validate(['opening_minor' => 'required|integer|min:0|max:99999999']);

        return $billing->openRegister($user->restaurant_id, $user->branch_id, $id, $user, (int) $data['opening_minor']);
    });
    Route::post('/staff/register-sessions/{id}/close', function (Request $request, int $id, BillingService $billing) use ($staff, $scope) {
        $user = $staff($request, 'payments.record');
        $data = $request->validate(['actual_minor' => 'required|integer|min:0|max:99999999', 'notes' => 'nullable|string|max:250']);
        $session = $scope(CashSession::class, $user)->where('user_id', $user->id)->findOrFail($id);

        return $billing->closeRegister($session, (int) $data['actual_minor'], $data['notes'] ?? null);
    });
    Route::post('/staff/register-sessions/{id}/adjustments', function (Request $request, int $id, BillingService $billing) use ($staff, $scope) {
        $user = $staff($request, 'payments.record');
        $data = $request->validate([
            'amount_minor' => 'required|integer|min:-99999999|max:99999999|not_in:0',
            'reason' => 'required|string|max:250', 'idempotency_key' => 'required|uuid',
        ]);
        $session = $scope(CashSession::class, $user)->where('user_id', $user->id)->findOrFail($id);

        return $billing->adjustRegister($session, $user, (int) $data['amount_minor'], $data['reason'], $data['idempotency_key']);
    });
    Route::post('/staff/register-sessions/{id}/review', function (Request $request, int $id, BillingService $billing) use ($staff, $scope) {
        $user = $staff($request, 'registers.review');
        $data = $request->validate(['note' => 'required|string|max:250']);
        $session = $scope(CashSession::class, $user)->findOrFail($id);
        $billing->reviewRegisterVariance($session, $user, $data['note']);

        return response()->noContent();
    });
    Route::post('/staff/invoices/{id}/pay', function (Request $r, $id) use ($staff, $scope) {
        $u = $staff($r, 'payments.record');
        $v = $r->validate(['method' => 'required|in:cash,card,raast,bank,wallet', 'amount_minor' => 'required|integer|min:1|max:99999999', 'tendered_minor' => 'required_if:method,cash|integer|min:1|max:99999999', 'reference' => 'nullable|string|max:64', 'idempotency_key' => 'required|uuid']);

        return app(BillingService::class)->pay($scope(Invoice::class, $u)->findOrFail($id), $v, $u);
    });
    Route::post('/staff/payments/{id}/verify', function (Request $r, $id) use ($staff, $scope) {
        $u = $staff($r, 'payments.verify');

        return app(BillingService::class)->verify($scope(Payment::class, $u)->findOrFail($id), $u);
    });
    Route::get('/staff/printers', function (Request $request) use ($staff, $scope) {
        $user = $staff($request, 'printers.manage');
        $devices = $scope(PrinterDevice::class, $user)->orderBy('name')->get(['id', 'name', 'is_active']);
        $jobs = PrintJob::query()->where('restaurant_id', $user->restaurant_id)->whereIn('printer_id', $devices->pluck('id'))
            ->latest('id')->limit(50)->get(['id', 'printer_id', 'kind', 'status', 'attempts', 'last_error', 'created_at']);

        return ['devices' => $devices, 'jobs' => $jobs];
    });
    Route::post('/staff/printers', function (Request $request) use ($staff) {
        $user = $staff($request, 'settings.manage');
        $data = $request->validate(['name' => 'required|string|max:120', 'host' => 'required|ipv4']);
        abort_unless(ReceiptSpooler::isLocalPrinter($data['host']), 422, 'Use a private LAN IPv4 address.');

        return PrinterDevice::query()->firstOrCreate(
            ['restaurant_id' => $user->restaurant_id, 'branch_id' => $user->branch_id, 'host' => $data['host'], 'port' => 9100],
            ['name' => $data['name'], 'kind' => 'network'],
        );
    });
    Route::post('/staff/print-jobs/{id}/retry', function (Request $request, int $id) use ($staff, $scope) {
        $user = $staff($request, 'printers.manage');
        $deviceIds = $scope(PrinterDevice::class, $user)->select('id');
        $job = PrintJob::query()->where('restaurant_id', $user->restaurant_id)->whereIn('printer_id', $deviceIds)->findOrFail($id);
        abort_unless(PrintJob::query()->whereKey($job->id)->where('status', 'failed')
            ->update(['status' => 'queued', 'last_error' => null]), 409, 'Only a failed connection can be retried safely.');

        return response()->noContent();
    });
    Route::post('/staff/invoices/{id}/receipt', function (Request $request, int $id, ReceiptSpooler $spooler) use ($staff, $scope) {
        $user = $staff($request, 'printers.manage');
        $data = $request->validate(['printer_id' => 'required|integer|min:1']);
        $invoice = $scope(Invoice::class, $user)->findOrFail($id);
        $printer = $scope(PrinterDevice::class, $user)->findOrFail($data['printer_id']);
        $job = $spooler->enqueue($invoice, $printer);

        return $job->only(['id', 'status']);
    });
    Route::get('/staff/kitchen/stations', function (Request $request) use ($staff, $scope) {
        $permission = $request->user()->hasPermission('kitchen.view') ? 'kitchen.view' : 'menu.manage';

        return $scope(KitchenStation::class, $staff($request, $permission))->where('is_active', true)
            ->orderBy('sort')->orderBy('name')->get(['id', 'name']);
    });
    Route::post('/staff/kitchen/stations', function (Request $request) use ($staff) {
        $user = $staff($request, 'menu.manage');
        $data = $request->validate(['name' => 'required|string|max:120', 'code' => 'required|alpha_dash:ascii|max:32']);
        $station = KitchenStation::query()->firstOrCreate(
            ['restaurant_id' => $user->restaurant_id, 'branch_id' => $user->branch_id, 'code' => Str::upper($data['code'])],
            ['name' => $data['name']],
        );
        abort_if($station->name !== $data['name'], 409, 'This branch already uses that station code.');

        return $station;
    });
    $branchAlerts = function (Request $request) use ($staff, $scope) {
        $user = $staff($request, 'dashboard.view');
        $alerts = $scope(ActivityNotification::class, $user)->where('audience', 'staff');
        if (! in_array($user->role?->slug, ['owner', 'general_manager', 'branch_manager'], true)) {
            $alerts->where(fn ($query) => $query->whereNull('role_slug')->orWhere('role_slug', $user->role?->slug));
        }

        return $alerts;
    };
    require __DIR__.'/staff-commercial.php';
    require __DIR__.'/staff-dispatch.php';
    require __DIR__.'/staff-attendance.php';
    require __DIR__.'/staff-shifts.php';

    Route::get('/staff/notifications/preferences', function (Request $request) use ($staff) {
        $user = $staff($request, 'dashboard.view');

        return ['topics' => NotificationService::OPTIONAL_TOPICS, 'muted' => $user->muted_notice_types ?? []];
    });
    Route::post('/staff/notifications/preferences', function (Request $request) use ($staff) {
        $user = $staff($request, 'dashboard.view');
        $data = $request->validate([
            'muted' => 'present|array|list|max:'.count(NotificationService::OPTIONAL_TOPICS),
            'muted.*' => 'required|string|distinct|in:'.implode(',', array_keys(NotificationService::OPTIONAL_TOPICS)),
        ]);
        $user->forceFill(['muted_notice_types' => $data['muted']])->save();

        return response()->noContent();
    });
    Route::get('/staff/notifications', function (Request $request) use ($branchAlerts) {
        $alerts = $branchAlerts($request);
        $muted = $request->user()->muted_notice_types ?? [];
        if ($muted !== []) {
            $alerts->where(fn ($query) => $query->where('severity', 'critical')->orWhereNotIn('type', $muted));
        }

        return $alerts->latest('id')->limit(50)->get(['id', 'title', 'body', 'severity', 'created_at', 'acknowledged_at']);
    });
    Route::post('/staff/notifications/{id}/acknowledge', function (Request $request, int $id) use ($branchAlerts) {
        $alert = $branchAlerts($request)->findOrFail($id);
        $branchAlerts($request)->whereKey($alert->id)->whereNull('acknowledged_at')->update(['acknowledged_at' => now()]);

        return response()->noContent();
    });
    Route::get('/staff/service', fn (Request $r) => $scope(ServiceRequest::class, $staff($r, 'service.manage'))->where('status', 'open')->get());
    Route::post('/staff/service/{id}/complete', function (Request $r, $id) use ($staff, $scope) {
        $u = $staff($r, 'service.manage');
        $n = $scope(ServiceRequest::class, $u)->where('id', $id)->where('status', 'open')->update(['status' => 'completed', 'completed_by' => $u->id, 'completed_at' => now()]);
        abort_unless($n, 409);

        return response()->noContent();
    });
});
