<?php

use App\Models\MenuCategory;
use App\Models\ModifierGroup;
use App\Models\Product;
use App\Models\Restaurant;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

Route::get('/staff/menu-categories', function (Request $request) use ($staff) {
    $user = $staff($request, 'menu.manage');

    return MenuCategory::query()->where('restaurant_id', $user->restaurant_id)->orderBy('name')
        ->get(['id', 'name', 'service_role', 'is_active', 'available_from', 'available_until']);
});

Route::post('/staff/menu-categories/{id?}', function (Request $request, AuditLogger $audit, ?int $id = null) use ($staff) {
    $user = $staff($request, 'menu.manage');
    $data = $request->validate([
        'name' => 'required|string|max:120', 'service_role' => 'required|in:main,combo,side,drink,dessert,other',
        'is_active' => 'required|boolean',
        'available_from' => 'sometimes|nullable|date_format:H:i',
        'available_until' => 'sometimes|nullable|date_format:H:i',
    ]);
    foreach (['available_from', 'available_until'] as $field) {
        if (isset($data[$field])) {
            $data[$field] .= ':00';
        }
    }

    return DB::transaction(function () use ($user, $data, $id, $audit) {
        Restaurant::query()->whereKey($user->restaurant_id)->lockForUpdate()->firstOrFail();
        $slug = Str::slug($data['name']) ?: 'category-'.Str::lower(Str::random(10));
        $categories = MenuCategory::query()->where('restaurant_id', $user->restaurant_id);
        $matchingName = (clone $categories)->whereRaw('LOWER(name) = LOWER(?)', [$data['name']]);
        if ($id === null) {
            abort_if(isset($data['available_from']) && $data['available_from'] === ($data['available_until'] ?? null),
                422, 'Opening and closing times must differ.');
            abort_if($matchingName->exists() || (clone $categories)->where('slug', $slug)->exists(), 409, 'A category already uses this name.');
            $category = MenuCategory::query()->create($data + ['restaurant_id' => $user->restaurant_id, 'slug' => $slug]);
        } else {
            $category = $categories->findOrFail($id);
            $schedule = array_replace($category->only(['available_from', 'available_until']), $data);
            abort_if($schedule['available_from'] !== null && $schedule['available_from'] === $schedule['available_until'],
                422, 'Opening and closing times must differ.');
            abort_if($matchingName->where('id', '!=', $id)->exists(), 409, 'A category already uses this name.');
            $category->update($data);
        }
        $audit->log($user->restaurant_id, $user->id, 'menu.category_saved', 'menu_category', $category->id);

        return ['id' => $category->id];
    }, 3);
});

Route::post('/staff/menu-editor/{id}/variations/{variation?}', function (Request $request, AuditLogger $audit, int $id, ?int $variation = null) use ($staff) {
    $user = $staff($request, 'menu.manage');
    $data = $request->validate([
        'name' => 'required|string|max:100', 'price_delta_minor' => 'required|integer|min:-99999999|max:99999999',
        'is_active' => 'required|boolean', 'is_default' => 'required|boolean',
    ]);
    abort_if(! $data['is_active'] && $data['is_default'], 422, 'The default variation must be available.');

    return DB::transaction(function () use ($user, $data, $id, $variation, $audit) {
        $product = Product::query()->where('restaurant_id', $user->restaurant_id)->lockForUpdate()->findOrFail($id);
        $variants = $product->variations();
        $record = $variation === null ? $variants->make() : (clone $variants)->findOrFail($variation);
        $matchingName = (clone $variants)->whereRaw('LOWER(name) = LOWER(?)', [$data['name']]);
        if ($record->exists) {
            $matchingName->where('id', '!=', $record->id);
        }
        abort_if($matchingName->exists(), 409, 'A variation already uses this name.');
        if ($data['is_default']) {
            $variants->where('is_default', true)->update(['is_default' => false]);
        }
        $record->fill($data)->save();
        $audit->log($user->restaurant_id, $user->id, 'menu.variation_saved', 'product_variation', $record->id, ['product_id' => $product->id]);

        return ['id' => $record->id];
    }, 3);
});

Route::post('/staff/menu-editor/{id}/modifier-groups/{group?}', function (Request $request, AuditLogger $audit, int $id, ?int $group = null) use ($staff) {
    $user = $staff($request, 'menu.manage');
    $data = $request->validate([
        'name' => 'required|string|max:120',
        'update_shared' => 'sometimes|boolean',
        'min_select' => 'required|integer|min:0|max:30|lte:max_select',
        'max_select' => 'required|integer|min:1|max:30',
        'options' => 'required|array|list|min:1|max:50',
        'options.*' => 'required|array:id,name,price_delta_minor',
        'options.*.id' => 'nullable|integer|min:1|distinct',
        'options.*.name' => 'required|string|max:120|distinct:ignore_case',
        'options.*.price_delta_minor' => 'required|integer|min:-99999999|max:99999999',
    ]);
    abort_if($data['max_select'] > count($data['options']), 422, 'Maximum selections cannot exceed the number of options.');

    return DB::transaction(function () use ($user, $data, $id, $group, $audit) {
        Restaurant::query()->whereKey($user->restaurant_id)->lockForUpdate()->firstOrFail();
        $product = Product::query()->where('restaurant_id', $user->restaurant_id)->lockForUpdate()->findOrFail($id);
        $groups = $product->modifierGroups()->where('modifier_groups.restaurant_id', $user->restaurant_id)->get();
        $record = $group === null ? null : $groups->firstWhere('id', $group);
        abort_if($group !== null && ! $record, 404);
        abort_if($groups->contains(fn ($entry) => $entry->id !== $group && mb_strtolower($entry->name) === mb_strtolower($data['name'])),
            409, 'A modifier group already uses this name.');
        $usedBy = $record ? $record->products()->with('modifierGroups')->get() : collect([$product->load('modifierGroups')]);
        abort_if($usedBy->count() > 1 && ! ($data['update_shared'] ?? false), 409, 'Confirm the changes for every dish using this group.');
        foreach ($usedBy as $usedProduct) {
            $otherMinimums = $usedProduct->modifierGroups->where('id', '!=', $group)->sum(fn ($entry) => $entry->minimumSelections());
            abort_if($otherMinimums + $data['min_select'] > 30, 422, 'A dish can require at most 30 options.');
            abort_if($usedProduct->modifierGroups->contains(fn ($entry) => $entry->id !== $group && mb_strtolower($entry->name) === mb_strtolower($data['name'])),
                409, 'A dish already uses another modifier group with this name.');
        }
        $existing = $record ? $record->modifiers()->get() : collect();
        $existingIds = $existing->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
        $retired = $existing->where('is_active', false)->count();
        abort_if($data['min_select'] > count($data['options']) - $retired, 422, 'The group needs more active options to satisfy this minimum.');
        $submittedIds = collect($data['options'])->pluck('id')->filter()->map(fn ($id) => (int) $id)->sort()->values()->all();
        abort_if($existingIds !== $submittedIds, 409, 'Reload the current options before editing this group.');
        $attributes = [
            'name' => $data['name'], 'min_select' => $data['min_select'], 'max_select' => $data['max_select'],
            'selection' => $data['min_select'] ? 'required' : 'optional',
        ];
        if ($record) {
            $record->update($attributes);
        } else {
            $record = $product->modifierGroups()->create($attributes + ['restaurant_id' => $user->restaurant_id]);
        }
        foreach ($data['options'] as $i => $option) {
            $fields = ['name' => $option['name'], 'price_delta_minor' => $option['price_delta_minor'], 'sort' => $i];
            if (isset($option['id'])) {
                $record->modifiers()->whereKey($option['id'])->update($fields);
            } else {
                $record->modifiers()->create($fields);
            }
        }
        $audit->log($user->restaurant_id, $user->id, 'menu.modifier_group_saved', 'modifier_group', $record->id, ['product_id' => $product->id]);

        return ['id' => $record->id];
    }, 3);
});

Route::get('/staff/modifier-groups', function (Request $request) use ($staff) {
    $user = $staff($request, 'menu.manage');

    return ModifierGroup::query()->where('restaurant_id', $user->restaurant_id)->orderBy('name')->get(['id', 'name']);
});

Route::post('/staff/menu-editor/{id}/modifier-links/{group}', function (Request $request, int $id, int $group, AuditLogger $audit) use ($staff) {
    $user = $staff($request, 'menu.manage');
    $data = $request->validate(['linked' => 'required|boolean']);
    DB::transaction(function () use ($user, $data, $id, $group, $audit) {
        Restaurant::query()->whereKey($user->restaurant_id)->lockForUpdate()->firstOrFail();
        $product = Product::query()->where('restaurant_id', $user->restaurant_id)->findOrFail($id);
        $record = ModifierGroup::query()->where('restaurant_id', $user->restaurant_id)->findOrFail($group);
        $groups = $product->modifierGroups()->get();
        if ($groups->contains('id', $group) === (bool) $data['linked']) {
            return;
        }
        if ($data['linked']) {
            abort_if($groups->sum(fn ($entry) => $entry->minimumSelections()) + $record->minimumSelections() > 30,
                422, 'A dish can require at most 30 options.');
            abort_if($groups->contains(fn ($entry) => mb_strtolower($entry->name) === mb_strtolower($record->name)),
                409, 'This dish already uses a modifier group with this name.');
            $product->modifierGroups()->attach($group);
        } else {
            $product->modifierGroups()->detach($group);
        }
        $audit->log($user->restaurant_id, $user->id, 'menu.modifier_link_changed', 'product', $id,
            ['modifier_group_id' => $group, 'linked' => (bool) $data['linked']]);
    }, 3);

    return response()->noContent();
});

Route::post('/staff/modifier-groups/{group}/options/{id}/availability', function (Request $request, int $group, int $id, AuditLogger $audit) use ($staff) {
    $user = $staff($request, 'menu.manage');
    $data = $request->validate(['is_active' => 'required|boolean']);
    DB::transaction(function () use ($user, $data, $group, $id, $audit) {
        Restaurant::query()->whereKey($user->restaurant_id)->lockForUpdate()->firstOrFail();
        $record = ModifierGroup::query()->where('restaurant_id', $user->restaurant_id)->findOrFail($group);
        $option = $record->modifiers()->findOrFail($id);
        $available = (bool) $data['is_active'];
        if ($available === $option->is_active) {
            return;
        }
        abort_if(! $available && $record->activeModifiers()->count() <= $record->minimumSelections(),
            422, 'This option is required to meet the group’s minimum.');
        $option->update(['is_active' => $available]);
        $audit->log($user->restaurant_id, $user->id, 'menu.modifier_availability_changed', 'modifier', $id,
            ['modifier_group_id' => $group, 'is_active' => $available]);
    }, 3);

    return response()->noContent();
});
