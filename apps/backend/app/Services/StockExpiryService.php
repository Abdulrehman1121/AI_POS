<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\ActivityNotification;
use App\Models\Branch;
use App\Models\Ingredient;
use App\Models\InventoryLocation;
use App\Models\Restaurant;
use App\Models\StockBatch;
use Illuminate\Support\Carbon;

final class StockExpiryService
{
    public function scan(): int
    {
        $created = 0;
        foreach (Restaurant::query()->where('status', 'active')->select(['id', 'timezone'])->lazyById() as $restaurant) {
            $today = now($restaurant->timezone ?: 'UTC')->startOfDay();
            $locations = InventoryLocation::query()->where('restaurant_id', $restaurant->id)
                ->whereIn('branch_id', Branch::query()->where('restaurant_id', $restaurant->id)->where('is_active', true)->select('id'))
                ->get()->keyBy('id');
            $lots = StockBatch::query()->where('restaurant_id', $restaurant->id)->whereIn('location_id', $locations->keys())
                ->where('quantity_remaining', '>', 0)->where('expires_on', '<=', $today->copy()->addDays(3)->toDateString());
            foreach ($lots->lazyById() as $lot) {
                $created += (int) $this->notify($lot, $locations->get($lot->location_id), $today);
            }
        }

        return $created;
    }

    public function observe(StockBatch $lot): void
    {
        if ($lot->expires_on === null) {
            return;
        }
        $location = InventoryLocation::query()->where('restaurant_id', $lot->restaurant_id)->findOrFail($lot->location_id);
        $timezone = Restaurant::query()->whereKey($lot->restaurant_id)->value('timezone') ?: 'UTC';
        $this->notify($lot, $location, now($timezone)->startOfDay());
    }

    private function notify(StockBatch $lot, InventoryLocation $location, Carbon $today): bool
    {
        if ($lot->expires_on === null || $lot->quantity_remaining <= 0 || $lot->expires_on > $today->copy()->addDays(3)->toDateString()) {
            return false;
        }
        $expired = $lot->expires_on < $today->toDateString();
        $type = $expired ? 'stock.expired' : 'stock.expiring';
        $ingredient = Ingredient::query()->where('restaurant_id', $lot->restaurant_id)->findOrFail($lot->ingredient_id);
        $alert = ActivityNotification::query()->firstOrCreate(['dedupe_key' => $type.':'.$lot->id], [
            'restaurant_id' => $lot->restaurant_id, 'branch_id' => $location->branch_id,
            'audience' => 'staff', 'role_slug' => 'inventory_manager', 'type' => $type,
            'severity' => $expired ? 'critical' : 'warning',
            'title' => $ingredient->name.($expired ? ' lot expired' : ' lot expires soon'),
            'body' => 'Lot '.$lot->id.' · '.$location->name.' · '.$lot->expires_on,
            'data' => ['lot_id' => $lot->id, 'ingredient_id' => $lot->ingredient_id],
        ]);

        return $alert->wasRecentlyCreated;
    }
}
