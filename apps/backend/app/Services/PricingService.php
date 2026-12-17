<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\MenuCategory;
use App\Models\Modifier;
use App\Models\Product;
use App\Models\ProductBranchPrice;
use App\Models\Restaurant;
use App\Support\DomainException;
use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

final class PricingService
{
    public function __construct(
        private readonly SettingStore $settings,
        private readonly PromotionService $promotions,
    ) {}

    /** @return list<array<string, mixed>> */
    public function menu(Restaurant $restaurant, int $branchId): array
    {
        $moment = now()->timezone($restaurant->timezone ?: 'Asia/Karachi');
        $branchPrices = ProductBranchPrice::query()->where('branch_id', $branchId)->get()->keyBy('product_id');
        $products = Product::query()->where('restaurant_id', $restaurant->id)
            ->where('is_active', true)->where('sold_out', false)
            ->with(['category', 'translations', 'variations' => fn ($query) => $query->where('is_active', true), 'modifierGroups.modifiers'])->orderBy('sort')->orderBy('id')->get();

        return $products->filter(function (Product $product) use ($branchPrices, $moment): bool {
            $category = $product->category;

            return (! $category || ($category->is_active && $this->categoryOpen($category, $moment)))
                && ($branchPrices->get($product->id)?->is_available ?? true);
        })->map(function (Product $product) use ($branchPrices): array {
            $branchPrice = $branchPrices->get($product->id);
            $unit = $this->unitPrice($product, $branchPrice, null);

            return $product->only(['id', 'restaurant_id', 'category_id', 'name', 'description', 'serves',
                'cuisine', 'spice_level', 'diet', 'allergens', 'category', 'translations'])
                + [
                    'price_minor' => $unit['price'],
                    'base_price_minor' => (int) ($branchPrice?->price_minor ?? $product->price_minor),
                    'default_variation_id' => $unit['variation_id'],
                    'variations' => $product->variations->map(fn ($variation) => $variation->only(['id', 'name', 'price_delta_minor']))->values(),
                    'modifier_groups' => $product->modifierGroups->map(fn ($group) => [
                        'id' => $group->id, 'name' => $group->name,
                        'minimum' => $group->selection === 'required' ? max(1, $group->min_select) : $group->min_select,
                        'maximum' => $group->max_select,
                        'options' => $group->modifiers->map(fn ($modifier) => $modifier->only(['id', 'name', 'price_delta_minor']))->values(),
                    ])->values(),
                    'image_url' => preg_match('#^/menu-assets/[a-z0-9-]+\.(?:webp|jpg|png)$#D', (string) $product->image_path)
                        ? $product->image_path : null,
                ];
        })->values()->all();
    }

    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array<string, mixed>
     */
    public function quote(int $restaurantId, int $branchId, array $lines, ?string $coupon = null, ?int $customerId = null, int $deliveryFee = 0, ?CarbonInterface $at = null): array
    {
        $restaurant = Restaurant::query()->findOrFail($restaurantId);
        $moment = Carbon::parse($at ?? now())->timezone($restaurant->timezone ?: 'Asia/Karachi');
        $pricedLines = [];
        foreach ($lines as $index => $line) {
            $pricedLines[] = $this->priceLine($restaurantId, $branchId, $line, $moment, $index);
        }

        $subtotal = array_sum(array_column($pricedLines, 'line_total_minor'));
        $promo = $this->promotions->resolve($restaurantId, $branchId, $pricedLines, $subtotal, $coupon, $customerId, $moment);
        $discount = min($subtotal, $promo['discount_minor']);
        $config = $this->settings->many(
            ['sales_tax_bps', 'secondary_tax_bps', 'prices_include_tax', 'service_charge_bps', 'tax_on_service'],
            $restaurantId,
            $branchId,
        );
        $taxBps = (int) $config['sales_tax_bps'] + (int) $config['secondary_tax_bps'];
        $serviceBps = (int) $config['service_charge_bps'];
        $includeTax = (bool) $config['prices_include_tax'];
        $after = $subtotal - $discount;
        $deliveryFee = max(0, $deliveryFee);

        if ($includeTax) {
            $included = Money::splitInclusive($after, $taxBps);
            $service = Money::applyBps($after, $serviceBps);
            $serviceTax = $config['tax_on_service'] ? Money::applyBps($service, $taxBps) : 0;
            $deliveryTax = Money::applyBps($deliveryFee, $taxBps);
            $tax = $included['tax'] + $serviceTax + $deliveryTax;
            $total = $after + $service + $serviceTax + $deliveryFee + $deliveryTax;
        } else {
            $service = Money::applyBps($after, $serviceBps);
            $taxable = $after + ($config['tax_on_service'] ? $service : 0) + $deliveryFee;
            $tax = Money::applyBps($taxable, $taxBps);
            $total = $after + $service + $tax + ($config['tax_on_service'] ? 0 : 0);
            if (! $config['tax_on_service']) {
                $total = $after + $service + $tax;
            }
            $total = $after + $service + $deliveryFee + $tax;
        }

        return [
            'lines' => $pricedLines,
            'subtotal_minor' => $subtotal,
            'discount_minor' => $discount,
            'service_minor' => $service,
            'tax_minor' => $tax,
            'delivery_fee_minor' => $deliveryFee,
            'total_minor' => $total,
            'tax_bps' => (int) $config['sales_tax_bps'],
            'secondary_tax_bps' => (int) $config['secondary_tax_bps'],
            'service_bps' => $serviceBps,
            'prices_include_tax' => $includeTax,
            'promotion_id' => $promo['promotion_ids'][0] ?? null,
            'promotion_ids' => $promo['promotion_ids'],
            'coupon_code' => $promo['coupon_code'],
        ];
    }

    /**
     * @param  array<string, mixed>  $line
     * @return array<string, mixed>
     */
    private function priceLine(int $restaurantId, int $branchId, array $line, CarbonInterface $moment, int $index): array
    {
        $qty = (int) ($line['qty'] ?? 0);
        if ($qty < 1 || $qty > 50) {
            throw new DomainException('Each line needs a quantity between 1 and 50.');
        }

        $product = Product::withoutGlobalScopes()
            ->with(['variations' => fn ($query) => $query->where('is_active', true), 'modifierGroups.modifiers', 'category'])
            ->where('restaurant_id', $restaurantId)
            ->whereNull('deleted_at')
            ->whereKey((int) $line['product_id'])
            ->first();
        if (! $product || ! $product->is_active) {
            throw new DomainException('A selected dish is not available.');
        }
        if ($product->sold_out) {
            throw new DomainException($product->name.' is sold out.');
        }
        if ($product->category && (! $product->category->is_active || ! $this->categoryOpen($product->category, $moment))) {
            throw new DomainException($product->name.' is not on the menu at this time.');
        }

        $branchPrice = ProductBranchPrice::query()
            ->where('product_id', $product->id)
            ->where('branch_id', $branchId)
            ->first();
        if ($branchPrice && ! $branchPrice->is_available) {
            throw new DomainException($product->name.' is not available at this branch.');
        }

        $unit = $this->unitPrice($product, $branchPrice, isset($line['variation_id']) ? (int) $line['variation_id'] : null);
        $variationId = $unit['variation_id'];
        $variationName = $unit['variation_name'];
        $unit = $unit['price'];

        $modifierIds = array_map('intval', $line['modifier_ids'] ?? []);
        if (count(array_unique($modifierIds)) !== count($modifierIds)) {
            throw new DomainException('Choose each customization only once per dish.');
        }
        $selected = [];
        $groups = $product->modifierGroups;
        if ($groups->isNotEmpty()) {
            $modifiers = Modifier::query()->whereIn('id', $modifierIds)->get()->keyBy('id');
            foreach ($modifierIds as $modifierId) {
                $modifier = $modifiers->get($modifierId);
                $group = $groups->first(fn ($group) => $group->modifiers->contains('id', $modifierId));
                if (! $modifier || ! $group) {
                    throw new DomainException('A customization is not valid for '.$product->name.'.');
                }
                $selected[] = $modifier;
            }
            foreach ($groups as $group) {
                $count = collect($selected)->where('modifier_group_id', $group->id)->count();
                $min = $group->selection === 'required' ? max(1, (int) $group->min_select) : (int) $group->min_select;
                $max = max($min, (int) $group->max_select);
                if ($count < $min || $count > $max) {
                    throw new DomainException('Choose the required options for '.$product->name.' ('.$group->name.').');
                }
            }
        } elseif ($modifierIds !== []) {
            throw new DomainException($product->name.' does not have those customizations.');
        }

        $modsPerUnit = array_sum(array_map(fn (Modifier $modifier) => (int) $modifier->price_delta_minor, $selected));
        $each = max(0, $unit + $modsPerUnit);
        if (isset($line['expected_unit_price_minor']) && (int) $line['expected_unit_price_minor'] !== $each) {
            throw new DomainException('The price of '.$product->name.' has changed. Review the updated menu before ordering.');
        }
        $course = $line['course'] ?? 'now';
        $recipe = $product->recipes()->where('is_current', true)->first();

        return [
            'product_id' => $product->id,
            'category_id' => $product->category_id,
            'variation_id' => $variationId,
            'recipe_id' => $recipe?->id,
            'recipe_version' => $recipe?->version,
            'name' => $variationName ? $product->name.' · '.$variationName : $product->name,
            'qty' => $qty,
            'unit_price_minor' => $unit,
            'modifiers_total_minor' => $modsPerUnit * $qty,
            'line_total_minor' => $each * $qty,
            'each_minor' => $each,
            'note' => isset($line['note']) ? mb_substr((string) $line['note'], 0, 500) : null,
            'course' => in_array($course, ['now', 'next', 'hold'], true) ? $course : 'now',
            'station_id' => $branchPrice?->station_id ?? $product->station_id,
            'prep_minutes' => $product->prep_minutes,
            'sort' => $index,
            'modifiers' => array_map(fn (Modifier $modifier) => [
                'modifier_id' => $modifier->id,
                'name' => $modifier->name,
                'price_delta_minor' => (int) $modifier->price_delta_minor,
                'ingredient_id' => $modifier->ingredient_id,
                'ingredient_qty_base' => (int) $modifier->ingredient_qty_base,
            ], $selected),
        ];
    }

    /** @return array{price: int, variation_id: ?int, variation_name: ?string} */
    private function unitPrice(Product $product, ?ProductBranchPrice $branchPrice, ?int $variationId): array
    {
        $base = (int) ($branchPrice?->price_minor ?? $product->price_minor);
        $variations = $product->variations->sortBy([['sort', 'asc'], ['id', 'asc']]);
        $variation = $variationId
            ? $variations->firstWhere('id', $variationId)
            : ($variations->firstWhere('is_default', true) ?? $variations->first());
        if ($variationId && ! $variation) {
            throw new DomainException('Selected variation does not belong to '.$product->name.'.');
        }

        return ['price' => max(0, $base + (int) $variation?->price_delta_minor), 'variation_id' => $variation?->id, 'variation_name' => $variation?->name];
    }

    private function categoryOpen(MenuCategory $category, CarbonInterface $moment): bool
    {
        $from = $category->available_from;
        $until = $category->available_until;
        if (! $from && ! $until) {
            return true;
        }
        $current = $moment->format('H:i:s');
        $from = $from ? (string) $from : null;
        $until = $until ? (string) $until : null;
        if ($from && $until && $from > $until) {
            return $current >= $from || $current <= $until;
        }
        if ($from && $current < $from) {
            return false;
        }
        if ($until && $current > $until) {
            return false;
        }

        return true;
    }
}
