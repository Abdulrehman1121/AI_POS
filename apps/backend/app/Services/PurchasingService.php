<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\GoodsReceipt;
use App\Models\GoodsReceiptItem;
use App\Models\IdempotencyRecord;
use App\Models\Ingredient;
use App\Models\InventoryLocation;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderItem;
use App\Models\Supplier;
use App\Models\SupplierPayment;
use App\Models\User;
use App\Support\DomainException;
use Illuminate\Support\Facades\DB;

final class PurchasingService
{
    public function __construct(
        private readonly InventoryService $inventory,
        private readonly SequenceService $sequence,
        private readonly AuditLogger $audit,
    ) {}

    /** @param array<string, mixed> $input */
    public function create(User $user, array $input): PurchaseOrder
    {
        return DB::transaction(function () use ($user, $input) {
            $scope = ['restaurant_id' => $user->restaurant_id, 'branch_id' => $user->branch_id];
            $signature = hash('sha256', json_encode(['purchase', $scope, $user->id, $input], JSON_THROW_ON_ERROR));
            $key = IdempotencyRecord::query()->firstOrCreate(
                ['restaurant_id' => $user->restaurant_id, 'key' => $input['idempotency_key']],
                ['resource_type' => 'purchase', 'request_hash' => $signature],
            );
            if ($key->resource_type !== 'purchase' || $key->request_hash !== $signature) {
                throw new DomainException('This idempotency key was already used for another transaction.', 409);
            }
            if ($key->resource_id) {
                return PurchaseOrder::query()->where($scope)->findOrFail($key->resource_id);
            }

            $supplier = Supplier::query()->where('restaurant_id', $user->restaurant_id)->where('is_active', true)->findOrFail($input['supplier_id']);
            $ingredients = Ingredient::query()->where('restaurant_id', $user->restaurant_id)
                ->whereIn('id', array_column($input['lines'], 'ingredient_id'))->count();
            if ($ingredients !== count($input['lines'])) {
                throw new DomainException('Each line must identify a distinct ingredient in this restaurant.');
            }
            $lines = array_map(fn (array $line) => $line + ['line_total_minor' => $line['unit_cost_minor'] * $line['quantity_base']], $input['lines']);
            $total = array_sum(array_column($lines, 'line_total_minor'));
            if ($total > 4294967295) {
                throw new DomainException('Purchase total exceeds the supported limit.');
            }

            $order = PurchaseOrder::query()->create($scope + [
                'supplier_id' => $supplier->id,
                'number' => $this->number((int) $user->branch_id, 'purchase', 'PO'),
                'status' => 'draft',
                'total_minor' => $total,
                'created_by' => $user->id,
            ]);
            foreach ($lines as $line) {
                PurchaseOrderItem::query()->create($line + ['purchase_order_id' => $order->id]);
            }
            $key->update(['resource_id' => $order->id]);

            return $order;
        }, 3);
    }

    public function approve(PurchaseOrder $order, User $user): PurchaseOrder
    {
        return DB::transaction(function () use ($order, $user) {
            $locked = PurchaseOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'draft') {
                $locked->update(['status' => 'approved', 'approved_at' => now()]);
                $this->audit->log((int) $locked->restaurant_id, $user->id, 'purchase.approved', 'purchase_order', (int) $locked->id);
            } elseif (! in_array($locked->status, ['approved', 'partially_received', 'received'], true)) {
                throw new DomainException('This purchase cannot be approved.');
            }

            return $locked;
        }, 3);
    }

    /** @param array{location_id: int, expires_on?: ?string, idempotency_key?: string, lines?: list<array{ingredient_id: int, quantity_base: int}>} $input */
    public function receive(PurchaseOrder $order, User $user, array $input): GoodsReceipt
    {
        $locationId = (int) $input['location_id'];
        $expiresOn = $input['expires_on'] ?? null;
        $key = isset($input['idempotency_key']) ? strtolower($input['idempotency_key']) : null;
        $requested = isset($input['lines']) ? array_map('intval', array_column($input['lines'], 'quantity_base', 'ingredient_id')) : null;
        if ($requested !== null) {
            ksort($requested, SORT_NUMERIC);
        }
        $hash = hash('sha256', json_encode([$locationId, $expiresOn, $requested], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($order, $user, $locationId, $expiresOn, $key, $requested, $hash) {
            $locked = PurchaseOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $receipts = $locked->receipts();
            $existing = $key === null ? $receipts->whereNull('request_key')->first() : $receipts->where('request_key', $key)->first();
            if ($existing) {
                $matches = $existing->request_hash === null
                    ? (int) $existing->location_id === $locationId && GoodsReceiptItem::query()->where('goods_receipt_id', $existing->id)->value('expires_on') === $expiresOn
                    : hash_equals($existing->request_hash, $hash);
                if (! $matches) {
                    throw new DomainException('This receipt was already submitted with different details.', 409);
                }

                return $existing;
            }
            if (! in_array($locked->status, ['approved', 'partially_received'], true)) {
                throw new DomainException('Only purchases with outstanding approved quantities may receive stock.');
            }
            InventoryLocation::query()->where('restaurant_id', $locked->restaurant_id)
                ->where('branch_id', $locked->branch_id)->findOrFail($locationId);

            $lines = $locked->items()->withReceivedQuantity()->orderBy('ingredient_id')->get();
            $outstanding = $lines->mapWithKeys(fn ($line) => [$line->ingredient_id => max(0, $line->quantity_base - $line->received_quantity)])->all();
            $quantities = $requested ?? array_filter($outstanding);
            if ($quantities === []) {
                throw new DomainException('The purchase has no outstanding quantities.');
            }
            foreach ($quantities as $ingredientId => $quantity) {
                if ($quantity > ($outstanding[$ingredientId] ?? 0)) {
                    throw new DomainException('A receipt quantity exceeds the outstanding amount on this purchase.');
                }
            }

            $receipt = $locked->receipts()->create([
                'restaurant_id' => $locked->restaurant_id, 'branch_id' => $locked->branch_id,
                'location_id' => $locationId, 'number' => $this->number((int) $locked->branch_id, 'goods_receipt', 'GR'),
                'received_by' => $user->id, 'received_at' => now(), 'request_key' => $key, 'request_hash' => $hash,
            ]);
            foreach ($lines as $line) {
                $quantity = $quantities[$line->ingredient_id] ?? 0;
                if ($quantity === 0) {
                    continue;
                }
                $batch = $this->inventory->receive($locked->restaurant_id, $locked->branch_id, $locationId, $line->ingredient_id,
                    $quantity, $line->unit_cost_minor, $expiresOn, 'purchase', $user->id);
                GoodsReceiptItem::query()->create([
                    'goods_receipt_id' => $receipt->id, 'ingredient_id' => $line->ingredient_id,
                    'batch_id' => $batch->id, 'quantity_base' => $quantity,
                    'unit_cost_minor' => $line->unit_cost_minor, 'expires_on' => $expiresOn,
                ]);
            }
            $locked->update(['status' => array_sum($quantities) === array_sum($outstanding) ? 'received' : 'partially_received']);
            $this->audit->log((int) $locked->restaurant_id, $user->id, 'purchase.received', 'goods_receipt', (int) $receipt->id);

            return $receipt;
        }, 3);
    }

    /** @param array{amount_minor: int, method: string, reference?: ?string, paid_on: string, idempotency_key: string} $input */
    public function recordPayment(PurchaseOrder $order, User $user, array $input): SupplierPayment
    {
        return DB::transaction(function () use ($order, $user, $input) {
            $locked = PurchaseOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $key = strtolower($input['idempotency_key']);
            $reference = $input['reference'] ?? null;
            $amount = (int) $input['amount_minor'];
            $previous = $locked->supplierPayments()->where('request_key', $key)->first();
            if ($previous) {
                if ((int) $previous->amount_minor !== $amount || $previous->method !== $input['method']
                    || $previous->reference !== $reference || $previous->paid_on !== $input['paid_on']) {
                    throw new DomainException('This payment was already submitted with different details.', 409);
                }

                return $previous;
            }
            if (! in_array($locked->status, ['partially_received', 'received'], true)) {
                throw new DomainException('Supplier payments require received stock.');
            }
            $receivedValue = $locked->items()->withReceivedQuantity()->get()
                ->sum(fn ($line) => (int) $line->received_quantity * (int) $line->unit_cost_minor);
            $paid = (int) $locked->supplierPayments()->sum('amount_minor');
            if ($amount > $receivedValue - $paid) {
                throw new DomainException('Payment exceeds the unpaid value of received stock.');
            }
            $payment = $locked->supplierPayments()->create([
                'restaurant_id' => $locked->restaurant_id, 'supplier_id' => $locked->supplier_id,
                'amount_minor' => $amount, 'method' => $input['method'], 'reference' => $reference,
                'paid_on' => $input['paid_on'], 'recorded_by' => $user->id, 'request_key' => $key,
            ]);
            $this->audit->log((int) $locked->restaurant_id, $user->id, 'purchase.payment_recorded', 'supplier_payment', (int) $payment->id,
                ['purchase_order_id' => $locked->id, 'amount_minor' => $amount]);

            return $payment;
        }, 3);
    }

    private function number(int $branch, string $series, string $prefix): string
    {
        $this->sequence->ensure($branch, $series);

        return $prefix.'-'.str_pad((string) $this->sequence->next($branch, $series), 6, '0', STR_PAD_LEFT);
    }
}
