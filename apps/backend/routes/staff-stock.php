<?php

use App\Models\InventoryBalance;
use App\Models\InventoryLocation;
use App\Models\Restaurant;
use App\Models\StockBatch;
use App\Models\User;
use App\Services\InventoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

$branchBalance = fn (User $user, int $id) => InventoryBalance::query()->where('restaurant_id', $user->restaurant_id)
    ->whereIn('location_id', InventoryLocation::query()->where('restaurant_id', $user->restaurant_id)
        ->where('branch_id', $user->branch_id)->select('id'))->findOrFail($id);
$stockDate = fn (User $user) => now(Restaurant::query()->whereKey($user->restaurant_id)->value('timezone') ?: 'UTC')->toDateString();

Route::get('/staff/inventory/balances/{id}/lots', function (Request $request, int $id) use ($staff, $branchBalance, $stockDate) {
    $user = $staff($request, 'inventory.manage');
    $balance = $branchBalance($user, $id);
    $today = $stockDate($user);

    return [
        'date' => $today,
        'lots' => StockBatch::query()->where('restaurant_id', $user->restaurant_id)
            ->where('location_id', $balance->location_id)->where('ingredient_id', $balance->ingredient_id)
            ->where('quantity_remaining', '>', 0)->orderByRaw('CASE WHEN expires_on IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expires_on')->orderBy('id')->get(['id', 'quantity_remaining', 'expires_on', 'unit_cost_minor']),
    ];
});

Route::post('/staff/inventory/balances/{id}/adjustments', function (Request $request, InventoryService $inventory, int $id) use ($staff, $branchBalance, $stockDate) {
    $user = $staff($request, 'inventory.manage');
    $data = $request->validate([
        'action' => 'required|in:add,discard', 'quantity' => 'required|integer|min:1|max:100000000',
        'reason' => 'required|string|max:250', 'idempotency_key' => 'required|uuid',
        'lot_id' => 'prohibited_if:action,add|required_if:action,discard|integer|min:1',
        'unit_cost_minor' => 'prohibited_if:action,discard|required_if:action,add|integer|min:0|max:99999999',
        'expires_on' => 'prohibited_if:action,discard|nullable|date_format:Y-m-d',
    ]);

    return $inventory->adjustLot($branchBalance($user, $id), $user, $data, $stockDate($user));
});
