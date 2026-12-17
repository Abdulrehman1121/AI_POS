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
            } elseif (! in_array($locked->status, ['approved', 'received'], true)) {
                throw new DomainException('This purchase cannot be approved.');
            }

            return $locked;
        }, 3);
    }

    public function receive(PurchaseOrder $order, User $user, int $locationId, ?string $expiresOn): GoodsReceipt
    {
        return DB::transaction(function () use ($order, $user, $locationId, $expiresOn) {
            $locked = PurchaseOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $existing = GoodsReceipt::query()->where('purchase_order_id', $locked->id)->first();
            if ($existing) {
                $firstLine = GoodsReceiptItem::query()->where('goods_receipt_id', $existing->id)->firstOrFail();
                if ((int) $existing->location_id !== $locationId || $firstLine->expires_on !== $expiresOn) {
                    throw new DomainException('This purchase was already received with different receipt details.', 409);
                }

                return $existing;
            }
            if ($locked->status !== 'approved') {
                throw new DomainException('Approve the purchase before receiving it.');
            }
            InventoryLocation::query()->where('restaurant_id', $locked->restaurant_id)->where('branch_id', $locked->branch_id)->findOrFail($locationId);
            $receipt = GoodsReceipt::query()->create([
                'restaurant_id' => $locked->restaurant_id,
                'branch_id' => $locked->branch_id,
                'purchase_order_id' => $locked->id,
                'location_id' => $locationId,
                'number' => $this->number((int) $locked->branch_id, 'goods_receipt', 'GR'),
                'received_by' => $user->id,
                'received_at' => now(),
            ]);
            foreach (PurchaseOrderItem::query()->where('purchase_order_id', $locked->id)->orderBy('ingredient_id')->get() as $line) {
                $batch = $this->inventory->receive($locked->restaurant_id, $locked->branch_id, $locationId, $line->ingredient_id,
                    $line->quantity_base, $line->unit_cost_minor, $expiresOn, 'purchase', $user->id);
                GoodsReceiptItem::query()->create([
                    'goods_receipt_id' => $receipt->id,
                    'ingredient_id' => $line->ingredient_id,
                    'batch_id' => $batch->id,
                    'quantity_base' => $line->quantity_base,
                    'unit_cost_minor' => $line->unit_cost_minor,
                    'expires_on' => $expiresOn,
                ]);
            }
            $locked->update(['status' => 'received']);
            $this->audit->log((int) $locked->restaurant_id, $user->id, 'purchase.received', 'goods_receipt', (int) $receipt->id);

            return $receipt;
        }, 3);
    }

    private function number(int $branch, string $series, string $prefix): string
    {
        $this->sequence->ensure($branch, $series);

        return $prefix.'-'.str_pad((string) $this->sequence->next($branch, $series), 6, '0', STR_PAD_LEFT);
    }
}
