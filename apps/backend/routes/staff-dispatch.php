<?php

use App\Models\Branch;
use App\Models\DeliveryZone;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/staff/delivery/options', function (Request $request) use ($staff, $scope) {
    $permission = $request->user()->hasPermission('orders.create') ? 'orders.create' : 'delivery.manage';
    $user = $staff($request, $permission);

    return [
        'enabled' => (bool) Branch::query()->findOrFail($user->branch_id)->accepts_remote_orders,
        'zones' => $scope(DeliveryZone::class, $user)->where('is_active', true)->get(['id', 'name', 'fee_minor', 'min_order_minor']),
    ];
});
Route::post('/staff/delivery/settings', function (Request $request) use ($staff) {
    $user = $staff($request, 'settings.manage');
    $input = $request->validate(['enabled' => 'required|boolean']);
    Branch::query()->where('restaurant_id', $user->restaurant_id)->whereKey($user->branch_id)
        ->update(['accepts_remote_orders' => $input['enabled']]);

    return response()->noContent();
});
Route::post('/staff/delivery/zones', function (Request $request) use ($staff) {
    $user = $staff($request, 'settings.manage');
    $input = $request->validate([
        'name' => 'required|string|max:100', 'fee_minor' => 'required|integer|min:0|max:99999999',
        'min_order_minor' => 'required|integer|min:0|max:99999999',
    ]);
    $zone = DeliveryZone::query()->firstOrCreate([
        'restaurant_id' => $user->restaurant_id, 'branch_id' => $user->branch_id, 'name' => $input['name'],
    ], $input + ['areas' => [$input['name']]]);
    abort_if((int) $zone->fee_minor !== (int) $input['fee_minor'] || (int) $zone->min_order_minor !== (int) $input['min_order_minor'],
        409, 'This zone already uses different fees.');

    return $zone;
});
Route::get('/staff/dispatch', function (Request $request) use ($staff, $scope) {
    $user = $staff($request, 'delivery.manage');

    return $scope(Order::class, $user)->whereIn('channel', ['pickup', 'delivery'])
        ->whereNotIn('status', ['completed', 'cancelled'])->latest('id')->limit(100)->get()->map(fn (Order $order) => $order->only(['id', 'number', 'channel', 'status', 'delivery_area', 'fulfillment_details']));
});
Route::post('/staff/dispatch/{id}/complete', function (Request $request, int $id, OrderService $orders) use ($staff, $scope) {
    $user = $staff($request, 'delivery.manage');
    DB::transaction(function () use ($scope, $user, $id, $request, $orders) {
        $order = $scope(Order::class, $user)->whereIn('channel', ['pickup', 'delivery'])->lockForUpdate()->findOrFail($id);
        if (in_array($order->status, ['served', 'completed'], true)) {
            return;
        }
        abort_unless($order->status === 'ready', 422, 'Only ready orders can be handed over.');
        if ($order->channel === 'pickup') {
            $data = $request->validate(['pickup_token' => 'required|string|max:16']);
            abort_unless(hash_equals((string) $order->pickup_token, strtoupper($data['pickup_token'])), 422, 'Verify the customer’s pickup code.');
        }
        $readyItems = $order->items()->where('status', 'ready')->pluck('id')->all();
        if ($readyItems !== []) {
            $orders->transition($order, 'served', $readyItems, $user);
        }

    }, 3);

    return response()->noContent();
})->middleware('throttle:30,1,dispatch-handover:');
