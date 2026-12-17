<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Ingredient;
use App\Models\InventoryBalance;
use App\Models\InventoryLocation;
use App\Models\InventoryMovement;
use App\Models\OrderItem;
use App\Models\Recipe;
use App\Models\Restaurant;
use App\Models\StockBatch;
use App\Models\User;
use App\Support\DomainException;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

final class InventoryService
{
    public function __construct(
        private readonly SettingStore $settings,
        private readonly NotificationService $notifications,
        private readonly AuditLogger $audit,
        private readonly StockExpiryService $expiry,
    ) {}

    public function consumeOrderItem(OrderItem $item): void
    {
        if ($item->deducted_at) {
            return;
        }

        $order = $item->order()->withoutGlobalScopes()->first();
        if (! $order) {
            return;
        }

        $location = $this->defaultLocation((int) $order->branch_id);
        if (! $location) {
            return;
        }

        $needs = $this->requirements($item);
        if ($needs === []) {
            $item->deducted_at = now();
            $item->save();

            return;
        }

        ksort($needs, SORT_NUMERIC);
        foreach ($needs as $ingredientId => $qty) {
            $this->deductStock($item, $location, (int) $ingredientId, (int) $qty);
        }

        $item->deducted_at = now();
        $item->save();
    }

    public function restoreOrderItem(OrderItem $item): void
    {
        if (! $item->deducted_at) {
            return;
        }

        $deductions = InventoryMovement::query()->where('restaurant_id', $item->restaurant_id)
            ->where('kind', 'consumption')->where('reference_type', 'order_item')->where('reference_id', $item->id)
            ->orderBy('location_id')->orderBy('ingredient_id')->get();
        foreach ($deductions as $deduction) {
            $key = 'restore:'.$item->id.':'.$deduction->ingredient_id;
            $balance = $this->lockBalance((int) $deduction->restaurant_id, (int) $deduction->location_id, (int) $deduction->ingredient_id);
            if (InventoryMovement::query()->where('dedupe_key', $key)->exists()) {
                continue;
            }
            if ($deduction->lot_allocations === null) {
                throw new DomainException('This earlier deduction has no lot record. Use an audited stock adjustment to restore it.', 409);
            }

            $batches = StockBatch::query()->where('restaurant_id', $deduction->restaurant_id)
                ->where('location_id', $deduction->location_id)->where('ingredient_id', $deduction->ingredient_id)
                ->whereIn('id', array_keys($deduction->lot_allocations))->orderBy('id')->lockForUpdate()->get();
            if ($batches->count() !== count($deduction->lot_allocations)) {
                throw new DomainException('An original stock lot is unavailable. Use an audited stock adjustment.', 409);
            }
            foreach ($batches as $batch) {
                $batch->increment('quantity_remaining', (int) $deduction->lot_allocations[$batch->id]);
                $this->expiry->observe($batch);
            }

            $quantity = -(int) $deduction->quantity_base;
            $balance->increment('quantity_base', $quantity);
            InventoryMovement::query()->create([
                'restaurant_id' => $deduction->restaurant_id, 'branch_id' => $deduction->branch_id,
                'location_id' => $deduction->location_id, 'ingredient_id' => $deduction->ingredient_id,
                'quantity_base' => $quantity, 'kind' => 'restoration', 'reference_type' => 'order_item',
                'reference_id' => $item->id, 'dedupe_key' => $key, 'lot_allocations' => $deduction->lot_allocations,
                'cost_minor' => $deduction->cost_minor === null ? null : -(int) $deduction->cost_minor,
            ]);
        }

        $item->deducted_at = null;
        $item->save();
    }

    public function acknowledgeWaste(OrderItem $item): void
    {
        $order = $item->order()->withoutGlobalScopes()->first();
        $location = $order ? $this->defaultLocation((int) $order->branch_id) : null;
        if (! $order || ! $location || ! $item->deducted_at) {
            return;
        }

        foreach ($this->requirements($item) as $ingredientId => $qty) {
            $dedupe = 'waste:'.$item->id.':'.$ingredientId;
            if (InventoryMovement::withoutGlobalScopes()->where('dedupe_key', $dedupe)->exists()) {
                continue;
            }
            InventoryMovement::withoutGlobalScopes()->create([
                'restaurant_id' => $item->restaurant_id,
                'branch_id' => $order->branch_id,
                'location_id' => $location->id,
                'ingredient_id' => $ingredientId,
                'quantity_base' => 0,
                'kind' => 'wastage',
                'reference_type' => 'order_item',
                'reference_id' => $item->id,
                'dedupe_key' => $dedupe,
                'note' => 'Prepared food was not restocked. Consumed base quantity '.$qty.'.',
            ]);
        }
    }

    public function receive(int $restaurantId, int $branchId, int $locationId, int $ingredientId, int $quantity, int $unitCost, ?string $expiresOn, string $source, ?int $userId = null): StockBatch
    {
        if ($quantity < 1) {
            throw new DomainException('Received quantity must be positive.');
        }

        return DB::transaction(function () use ($restaurantId, $branchId, $locationId, $ingredientId, $quantity, $unitCost, $expiresOn, $source, $userId) {
            $batch = StockBatch::withoutGlobalScopes()->create([
                'restaurant_id' => $restaurantId,
                'location_id' => $locationId,
                'ingredient_id' => $ingredientId,
                'quantity_received' => $quantity,
                'quantity_remaining' => $quantity,
                'unit_cost_minor' => $unitCost,
                'expires_on' => $expiresOn,
                'received_at' => now(),
                'source' => $source,
            ]);
            $this->changeBalance($restaurantId, $locationId, $ingredientId, $quantity);
            InventoryMovement::withoutGlobalScopes()->create([
                'restaurant_id' => $restaurantId,
                'branch_id' => $branchId,
                'location_id' => $locationId,
                'ingredient_id' => $ingredientId,
                'batch_id' => $batch->id,
                'quantity_base' => $quantity,
                'kind' => $source,
                'reference_type' => 'stock_batch',
                'reference_id' => $batch->id,
                'user_id' => $userId,
            ]);
            $this->alertIfLow($restaurantId, $branchId, $ingredientId, $locationId);

            $this->expiry->observe($batch);

            return $batch;
        });
    }

    public function adjustLot(InventoryBalance $balance, User $user, array $input, string $today): InventoryMovement
    {
        return DB::transaction(function () use ($balance, $user, $input, $today) {
            $locked = InventoryBalance::query()->whereKey($balance->id)->lockForUpdate()->firstOrFail();
            $adding = $input['action'] === 'add';
            $quantity = (int) $input['quantity'] * ($adding ? 1 : -1);
            $key = 'stock-adjust:'.$locked->id.':'.strtolower($input['idempotency_key']);
            $lots = StockBatch::query()->where('restaurant_id', $user->restaurant_id)
                ->where('location_id', $locked->location_id)->where('ingredient_id', $locked->ingredient_id);
            $previous = InventoryMovement::query()->where('dedupe_key', $key)->first();
            if ($previous) {
                $batch = (clone $lots)->find($previous->batch_id);
                $matchesLot = $batch && ($adding
                    ? (int) $batch->unit_cost_minor === (int) $input['unit_cost_minor'] && $batch->expires_on === ($input['expires_on'] ?? null)
                    : $batch->id === (int) $input['lot_id']);
                if (! $matchesLot || (int) $previous->quantity_base !== $quantity || $previous->note !== $input['reason']) {
                    throw new DomainException('This adjustment was already submitted with different details.', 409);
                }

                return $previous;
            }

            if ($adding) {
                if (isset($input['expires_on']) && $input['expires_on'] < $today) {
                    throw new DomainException('Choose an expiry date of today or later.');
                }
                $batch = $lots->create([
                    'restaurant_id' => $user->restaurant_id,
                    'location_id' => $locked->location_id,
                    'ingredient_id' => $locked->ingredient_id,
                    'quantity_received' => $quantity, 'quantity_remaining' => $quantity,
                    'unit_cost_minor' => (int) $input['unit_cost_minor'],
                    'expires_on' => $input['expires_on'] ?? null,
                    'received_at' => now(), 'source' => 'manual_add',
                ]);
                $this->expiry->observe($batch);
            } else {
                $batch = $lots->lockForUpdate()->findOrFail($input['lot_id']);
                if ((int) $batch->quantity_remaining < abs($quantity)) {
                    throw new DomainException('The discard exceeds the selected lot’s remaining quantity.');
                }
                $batch->decrement('quantity_remaining', abs($quantity));
            }
            $locked->increment('quantity_base', $quantity);
            $movement = InventoryMovement::query()->create([
                'restaurant_id' => $user->restaurant_id, 'branch_id' => $user->branch_id,
                'location_id' => $locked->location_id, 'ingredient_id' => $locked->ingredient_id,
                'batch_id' => $batch->id, 'quantity_base' => $quantity,
                'kind' => $adding ? 'manual_add' : 'manual_discard',
                'reference_type' => 'stock_batch', 'reference_id' => $batch->id,
                'dedupe_key' => $key, 'note' => $input['reason'], 'user_id' => $user->id,
                'cost_minor' => abs($quantity) * (int) $batch->unit_cost_minor,
            ]);
            $this->audit->log($user->restaurant_id, $user->id, 'inventory.adjusted', InventoryMovement::class, $movement->id, [
                'lot_id' => $batch->id, 'quantity_base' => $quantity,
            ]);
            $this->alertIfLow($user->restaurant_id, $user->branch_id, $locked->ingredient_id, $locked->location_id);

            return $movement;
        }, 3);
    }

    /** @return array<int, int> */
    private function requirements(OrderItem $item): array
    {
        $needs = [];
        if ($item->recipe_id) {
            $recipe = Recipe::withoutGlobalScopes()->with('items')->find($item->recipe_id);
            if ($recipe) {
                $yield = max(1, (int) $recipe->yield_bps);
                foreach ($recipe->items as $recipeItem) {
                    $qty = Money::divRound((int) $recipeItem->quantity_base * (int) $item->qty * 10000, $yield);
                    if ($qty > 0) {
                        $needs[(int) $recipeItem->ingredient_id] = ($needs[(int) $recipeItem->ingredient_id] ?? 0) + $qty;
                    }
                }
            }
        }

        $item->loadMissing('modifiers');
        foreach ($item->modifiers as $modifier) {
            if ($modifier->ingredient_id && $modifier->ingredient_qty_base) {
                $qty = (int) $modifier->ingredient_qty_base * (int) $item->qty;
                $needs[(int) $modifier->ingredient_id] = ($needs[(int) $modifier->ingredient_id] ?? 0) + $qty;
            }
        }

        return $needs;
    }

    private function deductStock(OrderItem $item, InventoryLocation $location, int $ingredientId, int $quantity): void
    {
        $restaurantId = (int) $item->restaurant_id;
        $branchId = (int) $location->branch_id;
        $locationId = (int) $location->id;
        $balance = $this->lockBalance($restaurantId, $locationId, $ingredientId);
        $key = 'consume:'.$item->id.':'.$ingredientId;
        if (InventoryMovement::query()->where('dedupe_key', $key)->exists()) {
            return;
        }

        $cost = 0;
        $left = $quantity;
        $allocations = [];
        $timezone = Restaurant::query()->whereKey($restaurantId)->value('timezone') ?: 'UTC';
        $today = now($timezone)->toDateString();
        $batches = StockBatch::query()->where('restaurant_id', $restaurantId)
            ->where('location_id', $locationId)->where('ingredient_id', $ingredientId)
            ->where('quantity_remaining', '>', 0)
            ->where(fn ($query) => $query->whereNull('expires_on')->orWhere('expires_on', '>=', $today))
            ->orderByRaw('CASE WHEN expires_on IS NULL THEN 1 ELSE 0 END')
            ->orderBy('expires_on')->orderBy('id')->lockForUpdate()->get();
        foreach ($batches as $batch) {
            if ($left <= 0) {
                break;
            }
            $take = min($left, (int) $batch->quantity_remaining);
            $cost += $take * (int) $batch->unit_cost_minor;
            $allocations[$batch->id] = $take;
            $batch->decrement('quantity_remaining', $take);
            $left -= $take;
        }
        if ($left > 0) {
            if (! $this->settings->get('inventory_allow_negative', $restaurantId, $branchId)) {
                throw new DomainException('Not enough stock to prepare this dish.');
            }
            $cost = null;
        }

        $balance->decrement('quantity_base', $quantity);
        InventoryMovement::query()->create([
            'restaurant_id' => $restaurantId, 'branch_id' => $branchId,
            'location_id' => $locationId, 'ingredient_id' => $ingredientId,
            'quantity_base' => -$quantity, 'kind' => 'consumption', 'reference_type' => 'order_item',
            'reference_id' => $item->id, 'dedupe_key' => $key, 'cost_minor' => $cost, 'lot_allocations' => $allocations,
        ]);
        $this->alertIfLow($restaurantId, $branchId, $ingredientId, $locationId);
    }

    private function changeBalance(int $restaurantId, int $locationId, int $ingredientId, int $quantity): void
    {
        $balance = $this->lockBalance($restaurantId, $locationId, $ingredientId);
        $balance->quantity_base = (int) $balance->quantity_base + $quantity;
        $balance->save();
    }

    private function lockBalance(int $restaurantId, int $locationId, int $ingredientId): InventoryBalance
    {
        $balance = InventoryBalance::withoutGlobalScopes()
            ->where('location_id', $locationId)
            ->where('ingredient_id', $ingredientId)
            ->lockForUpdate()
            ->first();
        if ($balance) {
            return $balance;
        }

        return InventoryBalance::withoutGlobalScopes()->create([
            'restaurant_id' => $restaurantId,
            'location_id' => $locationId,
            'ingredient_id' => $ingredientId,
            'quantity_base' => 0,
        ]);
    }

    private function defaultLocation(int $branchId): ?InventoryLocation
    {
        return InventoryLocation::withoutGlobalScopes()
            ->where('branch_id', $branchId)
            ->orderByDesc('is_default')
            ->orderBy('id')
            ->first();
    }

    private function alertIfLow(int $restaurantId, int $branchId, int $ingredientId, int $locationId): void
    {
        $ingredient = Ingredient::withoutGlobalScopes()->find($ingredientId);
        $balance = InventoryBalance::withoutGlobalScopes()
            ->where('location_id', $locationId)
            ->where('ingredient_id', $ingredientId)
            ->first();
        if (! $ingredient || ! $balance || (int) $ingredient->reorder_level <= 0) {
            return;
        }
        if ((int) $balance->quantity_base <= (int) $ingredient->reorder_level) {
            $this->notifications->send(
                $restaurantId,
                $branchId,
                'stock.low',
                $ingredient->name.' is low',
                'On hand is '.$balance->quantity_base.' against a reorder level of '.$ingredient->reorder_level.'.',
                'warning',
                'inventory_manager',
            );
        }
    }
}
