<?php

use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\DiningTable;
use App\Models\FeedbackEntry;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Restaurant;
use App\Models\ServiceRequest;
use App\Models\User;
use App\Models\WaitingEntry;
use App\Services\BillingService;
use App\Services\OrderService;
use App\Services\PricingService;
use App\Services\SequenceService;
use App\Services\TableSessionService;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\Writer\SvgWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

Route::post('/login', function (Request $r) {
    $v = $r->validate(['email' => 'required|email', 'password' => 'required|string|max:255']);
    $u = User::where('email', $v['email'])->first();
    abort_unless($u && $u->is_active && ! $u->two_factor_confirmed_at && Hash::check($v['password'], $u->password), 401, 'Invalid credentials or unsupported authentication mode.');
    abort_unless($u->restaurant_id && $u->branch_id, 403, 'Branch assignment required.');

    $restaurant = Restaurant::query()->whereKey($u->restaurant_id)->where('status', 'active')->firstOrFail();

    return [
        'token' => $u->createToken('terminal', ['*'], now()->addHours(8))->plainTextToken,
        'user' => $u,
        'permissions' => $u->permissionSlugs(),
        'restaurant' => $restaurant->only(['name', 'currency']),
    ];
})->middleware('throttle:5,1');

$table = function (string $qr): DiningTable {
    $result = DiningTable::where('public_id', $qr)->where('qr_revoked', false)->firstOrFail();
    abort_unless(app(TableSessionService::class)->isTableActive($result), 404, 'This table is unavailable.');

    return $result;
};
Route::get('/menu/{qr}', function (string $qr, PricingService $pricing) use ($table) {
    $diningTable = $table($qr);
    $restaurant = Restaurant::query()->findOrFail($diningTable->restaurant_id);

    return [
        'table' => $diningTable->only(['name', 'public_id']),
        'restaurant' => $restaurant->only(['name', 'currency']),
        'products' => $pricing->menu($restaurant, (int) $diningTable->branch_id),
    ];
})->middleware('throttle:180,1,public-menu:');
Route::post('/menu/{qr}/join', function (Request $r, $qr) use ($table) {
    $v = $r->validate(['pin' => 'required|digits:4']);
    $j = app(TableSessionService::class)->join($table($qr), $v['pin']);

    return ['token' => $j['token']];
})->middleware('throttle:30,1,table-join:');
$guest = fn (Request $r) => app(TableSessionService::class)->authenticate((string) $r->bearerToken());
$lines = ['lines' => 'required|array|min:1|max:40', 'lines.*' => 'array:product_id,qty,note,expected_unit_price_minor', 'lines.*.product_id' => 'required|integer|min:1', 'lines.*.qty' => 'required|integer|min:1|max:50', 'lines.*.note' => 'nullable|string|max:500', 'lines.*.expected_unit_price_minor' => 'sometimes|integer|min:0|max:4294967295', 'idempotency_key' => 'required|uuid'];
Route::post('/guest/orders', function (Request $r) use ($guest, $lines) {
    $g = $guest($r);
    $s = $g['session'];
    $v = $r->validate($lines);

    return app(OrderService::class)->place($v + ['restaurant_id' => $s->restaurant_id, 'branch_id' => $s->branch_id, 'channel' => 'qr'], null, $s, $g['device']->id);
})->middleware('throttle:120,1,guest-order-write:');
Route::get('/guest/orders', function (Request $r) use ($guest) {
    $s = $guest($r)['session'];

    return Order::where('table_session_id', $s->id)->with('items')->get();
})->middleware('throttle:300,1,guest-order-read:');
Route::post('/guest/service', function (Request $r) use ($guest) {
    $s = $guest($r)['session'];
    $v = $r->validate(['type' => 'required|in:waiter,water,tissues,cutlery,bill,assistance']);

    return ServiceRequest::firstOrCreate($v + ['restaurant_id' => $s->restaurant_id, 'branch_id' => $s->branch_id, 'dining_table_id' => $s->dining_table_id, 'table_session_id' => $s->id, 'status' => 'open']);
})->middleware('throttle:100,1,guest-service:');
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
Route::middleware(['auth:sanctum', 'throttle:300,1,staff:'])->group(function () use ($lines) {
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
    Route::get('/staff/tables', function (Request $r) use ($staff, $scope) {
        return $scope(DiningTable::class, $staff($r, 'tables.session'))->get();
    });
    Route::post('/staff/tables/{id}/open', function (Request $r, $id) use ($staff, $scope) {
        $u = $staff($r, 'tables.session');
        $v = $r->validate(['guests' => 'required|integer|min:1|max:100']);
        $j = app(TableSessionService::class)->open($scope(DiningTable::class, $u)->findOrFail($id), $u->id, $v['guests'], true);

        return ['session_id' => $j['session']->id, 'pin' => $j['pin']];
    });
    Route::post('/staff/tables/{id}/close', function (Request $request, int $id, TableSessionService $sessions) use ($staff, $scope) {
        $user = $staff($request, 'tables.session');
        $table = $scope(DiningTable::class, $user)->findOrFail($id);
        $session = $table->sessions()->where('status', 'open')->firstOrFail();
        $sessions->close($session, $user->id);

        return response()->noContent();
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
    Route::get('/staff/orders', fn (Request $r) => $scope(Order::class, $staff($r, 'orders.view'))->with(['items', 'table:id,name', 'invoices' => fn ($query) => $query->where('status', '!=', 'void')])
        ->latest()->limit(100)->get());
    Route::post('/staff/orders', function (Request $r) use ($staff, $lines) {
        $u = $staff($r, 'orders.create');

        return app(OrderService::class)->place($r->validate($lines) + ['restaurant_id' => $u->restaurant_id, 'branch_id' => $u->branch_id, 'channel' => 'pos'], $u);
    });
    Route::post('/staff/orders/{id}/transition', function (Request $r, $id) use ($staff, $scope) {
        $v = $r->validate(['status' => 'required|in:accepted,preparing,ready,served,cancelled', 'item_ids' => 'sometimes|array', 'item_ids.*' => 'integer']);
        $u = $staff($r, match ($v['status']) {
            'served' => 'orders.serve','cancelled' => 'orders.cancel',default => 'kitchen.update'
        });

        return app(OrderService::class)->transition($scope(Order::class, $u)->findOrFail($id), $v['status'], $v['item_ids'] ?? [], $u);
    });
    Route::post('/staff/orders/{id}/invoice', function (Request $r, $id) use ($staff, $scope) {
        $u = $staff($r, 'payments.record');

        return app(BillingService::class)->openForOrder($scope(Order::class, $u)->findOrFail($id), $u);
    });
    Route::get('/staff/invoices/{id}', function (Request $request, int $id) use ($staff, $scope) {
        return $scope(Invoice::class, $staff($request, 'payments.record'))->with('lines', 'payments')->findOrFail($id);
    });
    Route::post('/staff/orders/{id}/split', function (Request $request, int $id, BillingService $billing) use ($staff, $scope) {
        $user = $staff($request, 'payments.record');
        $data = $request->validate(['guests' => 'required|integer|min:2|max:12']);
        $order = $scope(Order::class, $user)->findOrFail($id);
        $parts = array_map(fn (int $guest) => ['label' => 'Guest '.$guest], range(1, (int) $data['guests']));

        return $billing->split($order, 'by_person', $parts, $user);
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
    Route::get('/staff/reports/sales', function (Request $request) use ($staff, $scope) {
        $user = $staff($request, 'reports.view');
        $data = $request->validate(['date' => 'sometimes|date_format:Y-m-d']);
        $timezone = Restaurant::query()->whereKey($user->restaurant_id)->value('timezone') ?: 'UTC';
        $date = Carbon::parse($data['date'] ?? 'today', $timezone)->startOfDay();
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

        return [
            'date' => $date->toDateString(), 'timezone' => $timezone,
            'net_sales_minor' => (int) $total->get('revenue'),
            'tax_minor' => (int) $total->get('tax'),
            'service_minor' => (int) $total->get('service'),
            'delivery_minor' => (int) $total->get('delivery'),
            'verified_payments_minor' => (int) (clone $collected)->sum('amount_minor'),
            'verified_payment_count' => $collected->count(),
        ];
    });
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
    Route::get('/staff/feedback', function (Request $request) use ($staff, $scope) {
        return $scope(FeedbackEntry::class, $staff($request, 'feedback.manage'))
            ->select('id', 'overall', 'comments', 'created_at')->latest()->limit(100)->get();
    });
    Route::get('/staff/registers', function (Request $request) use ($staff, $scope) {
        $user = $staff($request, 'payments.record');

        return [
            'registers' => $scope(CashRegister::class, $user)->where('is_active', true)->get(),
            'sessions' => $scope(CashSession::class, $user)->where('user_id', $user->id)->latest()->limit(20)->get(),
        ];
    });
    Route::post('/staff/registers/{id}/open', function (Request $request, int $id, BillingService $billing) use ($staff) {
        $user = $staff($request, 'payments.record');
        $data = $request->validate(['opening_minor' => 'required|integer|min:0|max:99999999']);

        return $billing->openRegister($user->restaurant_id, $user->branch_id, $id, $user, (int) $data['opening_minor']);
    });
    Route::post('/staff/register-sessions/{id}/close', function (Request $request, int $id, BillingService $billing) use ($staff, $scope) {
        $user = $staff($request, 'payments.record');
        $data = $request->validate(['actual_minor' => 'required|integer|min:0|max:99999999']);
        $session = $scope(CashSession::class, $user)->where('user_id', $user->id)->findOrFail($id);

        return $billing->closeRegister($session, (int) $data['actual_minor']);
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
    Route::get('/staff/service', fn (Request $r) => $scope(ServiceRequest::class, $staff($r, 'service.manage'))->where('status', 'open')->get());
    Route::post('/staff/service/{id}/complete', function (Request $r, $id) use ($staff, $scope) {
        $u = $staff($r, 'service.manage');
        $n = $scope(ServiceRequest::class, $u)->where('id', $id)->where('status', 'open')->update(['status' => 'completed', 'completed_by' => $u->id, 'completed_at' => now()]);
        abort_unless($n, 409);

        return response()->noContent();
    });
});
