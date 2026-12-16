<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Models\Promotion;
use App\Support\DomainException;
use App\Support\Money;
use Carbon\CarbonInterface;

final class PromotionService
{
    /**
     * @param  list<array<string, mixed>>  $lines
     * @return array{discount_minor: int, promotion_ids: list<int>, coupon_code: ?string}
     */
    public function resolve(int $restaurantId, int $branchId, array $lines, int $subtotal, ?string $coupon, ?int $customerId, CarbonInterface $moment): array
    {
        $promotions = Promotion::withoutGlobalScopes()
            ->where('restaurant_id', $restaurantId)
            ->where('is_active', true)
            ->get();

        $couponPromo = null;
        if ($coupon !== null && $coupon !== '') {
            $couponPromo = $promotions->first(fn (Promotion $promotion) => strcasecmp((string) $promotion->code, $coupon) === 0);
            if (! $couponPromo || ! $this->isCurrentlyValid($couponPromo, $branchId, $customerId, $subtotal, $moment)) {
                throw new DomainException('That promotion code is not valid for this order.');
            }
        }

        $applied = [];
        if ($couponPromo) {
            $applied[] = $couponPromo;
        }

        $autos = $promotions->filter(fn (Promotion $promotion) => $promotion->auto_apply && $promotion->id !== $couponPromo?->id && $this->isCurrentlyValid($promotion, $branchId, $customerId, $subtotal, $moment));
        if ($couponPromo && ! $couponPromo->stackable) {
            $autos = collect();
        }

        $stackable = $autos->filter(fn (Promotion $promotion) => $promotion->stackable);
        $exclusive = $autos->reject(fn (Promotion $promotion) => $promotion->stackable);
        foreach ($stackable as $promotion) {
            $applied[] = $promotion;
        }
        if (! $couponPromo && $exclusive->isNotEmpty()) {
            $best = null;
            $bestDiscount = -1;
            foreach ($exclusive as $promotion) {
                $discount = $this->discountFor($promotion, $lines, $subtotal);
                if ($discount > $bestDiscount) {
                    $best = $promotion;
                    $bestDiscount = $discount;
                }
            }
            if ($best && $bestDiscount > 0) {
                $applied[] = $best;
            }
        }

        $discount = 0;
        $ids = [];
        foreach ($applied as $promotion) {
            $piece = $this->discountFor($promotion, $lines, $subtotal);
            if ($promotion->max_discount_minor) {
                $piece = min($piece, (int) $promotion->max_discount_minor);
            }
            if ($piece <= 0) {
                continue;
            }
            $discount += $piece;
            $ids[] = $promotion->id;
        }

        return [
            'discount_minor' => min($subtotal, $discount),
            'promotion_ids' => $ids,
            'coupon_code' => $couponPromo?->code,
        ];
    }

    public function isCurrentlyValid(Promotion $promotion, int $branchId, ?int $customerId, int $subtotal, CarbonInterface $moment): bool
    {
        if ($promotion->usage_limit !== null && $promotion->used_count >= $promotion->usage_limit) {
            return false;
        }
        if ($subtotal < (int) $promotion->min_subtotal_minor) {
            return false;
        }
        if ($promotion->starts_at && $moment->lt($promotion->starts_at)) {
            return false;
        }
        if ($promotion->ends_at && $moment->gt($promotion->ends_at)) {
            return false;
        }
        $branches = $promotion->branch_ids ?? [];
        if ($branches !== [] && ! in_array($branchId, array_map('intval', $branches), true)) {
            return false;
        }
        $current = $moment->format('H:i:s');
        if ($promotion->daily_start && $current < (string) $promotion->daily_start) {
            return false;
        }
        if ($promotion->daily_end && $current > (string) $promotion->daily_end) {
            return false;
        }
        if ($promotion->type === 'first_order') {
            if (! $customerId) {
                return false;
            }
            $prior = Order::withoutGlobalScopes()
                ->where('customer_id', $customerId)
                ->where('restaurant_id', $promotion->restaurant_id)
                ->whereNotIn('status', ['cancelled', 'held'])
                ->exists();
            if ($prior) {
                return false;
            }
        }

        return true;
    }

    /** @param  list<array<string, mixed>>  $lines */
    public function discountFor(Promotion $promotion, array $lines, int $subtotal): int
    {
        $eligible = array_values(array_filter($lines, fn (array $line) => $this->lineEligible($promotion, $line)));
        $eligibleSubtotal = array_sum(array_column($eligible, 'line_total_minor'));
        if ($eligibleSubtotal <= 0) {
            return 0;
        }

        return match ($promotion->type) {
            'percent', 'first_order' => Money::applyBps($eligibleSubtotal, (int) $promotion->value),
            'fixed' => min((int) $promotion->value, $eligibleSubtotal),
            'bogo' => $this->bogo($eligible),
            default => 0,
        };
    }

    /** @param  array<string, mixed>  $line */
    private function lineEligible(Promotion $promotion, array $line): bool
    {
        $products = array_map('intval', $promotion->product_ids ?? []);
        $categories = array_map('intval', $promotion->category_ids ?? []);
        if ($products === [] && $categories === []) {
            return $promotion->type !== 'bogo';
        }
        if ($products !== [] && in_array((int) $line['product_id'], $products, true)) {
            return true;
        }

        return $categories !== [] && in_array((int) ($line['category_id'] ?? 0), $categories, true);
    }

    /** @param  list<array<string, mixed>>  $lines */
    private function bogo(array $lines): int
    {
        $units = [];
        foreach ($lines as $line) {
            for ($i = 0; $i < (int) $line['qty']; $i++) {
                $units[] = (int) $line['each_minor'];
            }
        }
        sort($units);
        $free = intdiv(count($units), 2);
        $discount = 0;
        for ($i = 0; $i < $free; $i++) {
            $discount += $units[$i];
        }

        return $discount;
    }
}
