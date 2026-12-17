<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\DeliveryZone;
use App\Models\IdempotencyRecord;
use App\Models\KitchenStation;
use App\Models\KitchenTicket;
use App\Models\KitchenTicketItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemModifier;
use App\Models\OrderStatusHistory;
use App\Models\Promotion;
use App\Models\TableSession;
use App\Models\User;
use App\Support\DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class OrderService
{
    /** @var array<string, list<string>> */
    private const ITEM_FLOW = [
        'held' => ['pending', 'cancelled'],
        'pending' => ['accepted', 'preparing', 'cancelled'],
        'accepted' => ['preparing', 'cancelled'],
        'preparing' => ['ready', 'cancelled'],
        'ready' => ['served', 'preparing'],
        'served' => [],
        'cancelled' => [],
    ];

    public function __construct(
        private readonly PricingService $pricing,
        private readonly SequenceService $sequences,
        private readonly InventoryService $inventory,
        private readonly NotificationService $notifications,
        private readonly OutboxService $outbox,
        private readonly AuditLogger $audit,
        private readonly TableState $tables,
        private readonly SettingStore $settings,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{order: Order, replay: bool}
     */
    public function place(array $input, ?User $actor = null, ?TableSession $session = null, ?int $deviceId = null): array
    {
        $restaurantId = (int) $input['restaurant_id'];
        $branchId = (int) $input['branch_id'];
        $key = isset($input['idempotency_key']) ? (string) $input['idempotency_key'] : null;
        $hash = $this->requestHash($input + ['session_id' => $session?->id, 'device_id' => $deviceId, 'actor_id' => $actor?->id]);

        if ($key) {
            $existing = $this->findIdempotency($restaurantId, $key);
            if ($existing) {
                return $this->replay($existing, $hash);
            }
        }

        $this->sequences->ensure($branchId, 'order');

        try {
            return DB::transaction(function () use ($input, $actor, $session, $deviceId, $restaurantId, $branchId, $key, $hash) {
                if ($key) {
                    IdempotencyRecord::withoutGlobalScopes()->create([
                        'restaurant_id' => $restaurantId,
                        'key' => $key,
                        'request_hash' => $hash,
                    ]);
                }

                if ($session) {
                    $session = TableSession::withoutGlobalScopes()->whereKey($session->id)->lockForUpdate()->first();
                    if (! $session || $session->status !== 'open') {
                        throw new DomainException('Table session is closed.', 401);
                    }
                    if ($session->expires_at && $session->expires_at->isPast()) {
                        throw new DomainException('Table session has expired.', 401);
                    }
                    if ((int) $session->branch_id !== $branchId) {
                        throw new DomainException('Table session does not belong to this branch.', 403);
                    }
                }

                $lines = $input['lines'] ?? [];
                if (! is_array($lines) || $lines === []) {
                    throw new DomainException('Add at least one dish.');
                }
                if (count($lines) > 40) {
                    throw new DomainException('An order can contain at most 40 lines.');
                }

                $channel = (string) ($input['channel'] ?? 'pos');
                if (! in_array($channel, ['qr', 'pos', 'takeaway', 'pickup', 'delivery', 'phone', 'online', 'walkin'], true)) {
                    throw new DomainException('Unknown order channel.');
                }

                $fulfillment = $input['fulfillment_details'] ?? null;
                $zone = null;
                if ($fulfillment) {
                    if (! Branch::query()->whereKey($branchId)->where('restaurant_id', $restaurantId)->where('accepts_remote_orders', true)->exists()) {
                        throw new DomainException('Pickup and delivery are disabled for this branch.');
                    }
                    if ($channel === 'delivery') {
                        $zone = DeliveryZone::query()->where('restaurant_id', $restaurantId)->where('branch_id', $branchId)
                            ->where('is_active', true)->findOrFail($fulfillment['zone_id']);
                        if ((int) $zone->fee_minor !== (int) $fulfillment['expected_fee_minor']) {
                            throw new DomainException('The delivery fee has changed. Review the selected zone.');
                        }
                    }
                }
                $customerId = isset($input['customer_id']) ? (int) $input['customer_id'] : null;
                if (isset($input['customer_public_id'])) {
                    $customerId = Customer::query()->where('restaurant_id', $restaurantId)->where('public_id', $input['customer_public_id'])->value('id');
                    if ($customerId === null) {
                        throw new DomainException('That customer is no longer available.');
                    }
                }
                $quote = $this->pricing->quote(
                    $restaurantId,
                    $branchId,
                    $lines,
                    isset($input['coupon']) ? (string) $input['coupon'] : null,
                    $customerId,
                    (int) ($zone?->fee_minor ?? $input['delivery_fee_minor'] ?? 0),
                );
                if ($zone && $quote['subtotal_minor'] < $zone->min_order_minor) {
                    throw new DomainException('The order is below this delivery zone’s minimum.');
                }
                $this->consumePromotions($quote['promotion_ids']);

                $hold = (bool) ($input['hold'] ?? false);
                $scheduled = ! empty($input['scheduled_for']);
                $branch = Branch::withoutGlobalScopes()->findOrFail($branchId);
                $prefix = (string) ($this->settings->get('order_prefix', $restaurantId, $branchId) ?: 'ORD');
                $number = $prefix.'-'.$branch->code.'-'.str_pad((string) $this->sequences->next($branchId, 'order'), 5, '0', STR_PAD_LEFT);

                $order = Order::withoutGlobalScopes()->create([
                    'restaurant_id' => $restaurantId,
                    'branch_id' => $branchId,
                    'public_id' => (string) Str::uuid(),
                    'number' => $number,
                    'channel' => $channel,
                    'status' => $hold ? 'held' : 'confirmed',
                    'dining_table_id' => $session?->dining_table_id,
                    'table_session_id' => $session?->id,
                    'customer_id' => $customerId,
                    'loyalty_rate' => $customerId === null ? null : max(0, min(65535,
                        (int) $this->settings->get('loyalty_points_per_100_rupees', $restaurantId, $branchId))),
                    'session_device_id' => $deviceId,
                    'guest_count' => (int) ($input['guest_count'] ?? $session?->guest_count ?? 1),
                    'note' => isset($input['note']) ? mb_substr((string) $input['note'], 0, 500) : null,
                    'subtotal_minor' => $quote['subtotal_minor'],
                    'discount_minor' => $quote['discount_minor'],
                    'service_minor' => $quote['service_minor'],
                    'tax_minor' => $quote['tax_minor'],
                    'total_minor' => $quote['total_minor'],
                    'tax_bps' => $quote['tax_bps'],
                    'secondary_tax_bps' => $quote['secondary_tax_bps'],
                    'service_bps' => $quote['service_bps'],
                    'prices_include_tax' => $quote['prices_include_tax'],
                    'promotion_id' => $quote['promotion_id'],
                    'coupon_code' => $quote['coupon_code'],
                    'idempotency_key' => $key,
                    'priority' => ($input['priority'] ?? 'normal') === 'rush' ? 'rush' : 'normal',
                    'scheduled_for' => $scheduled ? $input['scheduled_for'] : null,
                    'delivery_area' => $zone?->name ?? $input['delivery_area'] ?? null,
                    'fulfillment_details' => $fulfillment ? collect($fulfillment)->only(['name', 'phone', 'address'])->all() : null,
                    'delivery_fee_minor' => $quote['delivery_fee_minor'],
                    'pickup_token' => in_array($channel, ['pickup', 'takeaway'], true) ? strtoupper(Str::random(4)) : null,
                    'placed_by' => $actor?->id,
                    'waiter_id' => $input['waiter_id'] ?? $actor?->id,
                ]);

                foreach ($quote['lines'] as $line) {
                    $status = ($hold || $scheduled || $line['course'] === 'hold') ? 'held' : 'pending';
                    $item = OrderItem::withoutGlobalScopes()->create([
                        'restaurant_id' => $restaurantId,
                        'order_id' => $order->id,
                        'product_id' => $line['product_id'],
                        'variation_id' => $line['variation_id'],
                        'recipe_id' => $line['recipe_id'],
                        'recipe_version' => $line['recipe_version'],
                        'name_snapshot' => $line['name'],
                        'qty' => $line['qty'],
                        'unit_price_minor' => $line['unit_price_minor'],
                        'modifiers_total_minor' => $line['modifiers_total_minor'],
                        'line_total_minor' => $line['line_total_minor'],
                        'note' => $line['note'],
                        'status' => $status,
                        'station_id' => $line['station_id'],
                        'prep_minutes' => $line['prep_minutes'],
                        'course' => $line['course'],
                        'sort' => $line['sort'],
                    ]);
                    foreach ($line['modifiers'] as $modifier) {
                        OrderItemModifier::query()->create([
                            'order_item_id' => $item->id,
                            'modifier_id' => $modifier['modifier_id'],
                            'name_snapshot' => $modifier['name'],
                            'price_delta_minor' => $modifier['price_delta_minor'],
                            'ingredient_id' => $modifier['ingredient_id'],
                            'ingredient_qty_base' => $modifier['ingredient_qty_base'],
                        ]);
                    }
                    $this->deductIfNeeded($item->fresh(), $branchId);
                }

                $this->history($order, null, $order->status, $actor?->id, null);
                if ($order->status === 'confirmed') {
                    $this->routeKitchen($order);
                    $this->notifications->send($restaurantId, $branchId, 'order.placed', 'New order '.$order->number, $order->channel, $order->priority === 'rush' ? 'warning' : 'info', null, ['order_id' => $order->id]);
                }
                $this->outbox->record($restaurantId, $branchId, 'order.placed', [
                    'order_id' => $order->id,
                    'public_id' => $order->public_id,
                    'number' => $order->number,
                    'total_minor' => $order->total_minor,
                    'channel' => $order->channel,
                ]);
                $this->audit->log($restaurantId, $actor?->id, 'order.placed', 'order', (int) $order->id, ['number' => $order->number]);
                if ($order->dining_table_id) {
                    $this->tables->sync((int) $order->dining_table_id);
                }
                if ($key) {
                    IdempotencyRecord::withoutGlobalScopes()
                        ->where('restaurant_id', $restaurantId)
                        ->where('key', $key)
                        ->update(['resource_type' => 'order', 'resource_id' => $order->id, 'response' => ['order_id' => $order->id]]);
                }

                return ['order' => $order->fresh(['items.modifiers']), 'replay' => false];
            }, 3);
        } catch (UniqueConstraintViolationException) {
            if ($key) {
                $existing = $this->findIdempotency($restaurantId, $key);
                if ($existing) {
                    return $this->replay($existing, $hash);
                }
            }
            throw new DomainException('Could not save the order. Please retry.', 409);
        }
    }

    /** @param  list<int>  $itemIds */
    public function transition(Order $order, string $to, array $itemIds = [], ?User $actor = null, bool $restoreStock = false, ?string $restoreReason = null): Order
    {
        return DB::transaction(function () use ($order, $to, $itemIds, $actor, $restoreStock, $restoreReason) {
            $locked = Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'completed') {
                throw new DomainException('A completed order cannot change status. Use a refund.');
            }
            if ($restoreReason !== null && $locked->invoices()->where('status', '!=', 'void')->exists()) {
                throw new DomainException('Resolve the invoice before cancelling this order with a stock return.');
            }
            $items = OrderItem::withoutGlobalScopes()->where('order_id', $locked->id)->lockForUpdate()->get();
            if ($itemIds !== []) {
                $items = $items->whereIn('id', $itemIds);
            }
            foreach ($items as $item) {
                if ($item->status === $to) {
                    continue;
                }
                $allowed = self::ITEM_FLOW[$item->status] ?? [];
                if (! in_array($to, $allowed, true)) {
                    throw new DomainException('Cannot move '.$item->name_snapshot.' from '.$item->status.' to '.$to.'.');
                }
                $item->status = $to;
                $item->save();
                if ($to === 'cancelled') {
                    if ($item->deducted_at && $restoreStock) {
                        $this->inventory->restoreOrderItem($item);
                        $this->audit->log((int) $locked->restaurant_id, $actor?->id, 'order.stock_restored', 'order_item', (int) $item->id,
                            ['reason' => $restoreReason]);
                    } elseif ($item->deducted_at) {
                        $this->inventory->acknowledgeWaste($item);
                    }
                } else {
                    $this->deductIfNeeded($item->fresh(), (int) $locked->branch_id);
                    if ($to === 'pending') {
                        $this->routeKitchen($locked);
                    }
                }
            }
            $previousStatus = $locked->status;
            $this->rollup($locked, $actor?->id);
            $this->refreshTickets($locked);
            if ($locked->status === 'ready' && $previousStatus !== 'ready') {
                $this->notifications->send((int) $locked->restaurant_id, (int) $locked->branch_id, 'order.ready', 'Order '.$locked->number.' is ready', null, 'info', 'waiter', ['order_id' => $locked->id]);
            }
            if ($locked->dining_table_id) {
                $this->tables->sync((int) $locked->dining_table_id);
            }

            return $locked->fresh(['items.modifiers']);
        });
    }

    private function rollup(Order $order, ?int $userId): void
    {
        $items = OrderItem::withoutGlobalScopes()->where('order_id', $order->id)->get();
        $active = $items->where('status', '!=', 'cancelled');
        $next = match (true) {
            $active->isEmpty() => 'cancelled',
            $active->every(fn (OrderItem $item) => $item->status === 'served') => 'served',
            $active->contains(fn (OrderItem $item) => $item->status === 'ready') && $active->every(fn (OrderItem $item) => in_array($item->status, ['ready', 'served'], true)) => 'ready',
            $active->contains(fn (OrderItem $item) => in_array($item->status, ['preparing', 'accepted'], true)) => 'preparing',
            $active->contains(fn (OrderItem $item) => $item->status === 'pending') => 'confirmed',
            $active->every(fn (OrderItem $item) => $item->status === 'held') => 'held',
            default => $order->status,
        };
        if ($next === 'served') {
            $invoices = $order->invoices()->where('status', '!=', 'void')->get();
            if ($invoices->isNotEmpty() && $invoices->every(fn ($invoice) => $invoice->status === 'paid')) {
                $next = 'completed';
            }
        }

        if ($next !== $order->status) {
            $from = $order->status;
            $order->status = $next;
            $order->save();
            $this->history($order, $from, $next, $userId, null);
        }
    }

    private function deductIfNeeded(OrderItem $item, int $branchId): void
    {
        $stage = (string) $this->settings->get('inventory_deduct_on', (int) $item->restaurant_id, $branchId);
        $states = match ($stage) {
            'order' => ['pending', 'accepted', 'preparing', 'ready', 'served'],
            'served' => ['served'],
            default => ['preparing', 'ready', 'served'],
        };
        if (in_array($item->status, $states, true)) {
            $this->inventory->consumeOrderItem($item);
        }
    }

    private function routeKitchen(Order $order): void
    {
        $stations = KitchenStation::withoutGlobalScopes()
            ->where('branch_id', $order->branch_id)->where('restaurant_id', $order->restaurant_id)
            ->where('is_active', true)->orderBy('sort')->orderBy('id')->pluck('id');
        $items = OrderItem::withoutGlobalScopes()->where('order_id', $order->id)->where('status', 'pending')->get();
        foreach ($items as $item) {
            $stationId = $stations->contains($item->station_id) ? $item->station_id : $stations->first();
            if ($item->station_id !== $stationId) {
                $item->station_id = $stationId;
                $item->save();
            }
            if (! $stationId) {
                continue;
            }
            $ticket = KitchenTicket::withoutGlobalScopes()->firstOrCreate(
                ['order_id' => $order->id, 'station_id' => $stationId],
                ['restaurant_id' => $order->restaurant_id, 'branch_id' => $order->branch_id, 'status' => 'new'],
            );
            KitchenTicketItem::query()->firstOrCreate([
                'kitchen_ticket_id' => $ticket->id,
                'order_item_id' => $item->id,
            ]);
        }
    }

    private function refreshTickets(Order $order): void
    {
        $tickets = KitchenTicket::withoutGlobalScopes()->where('order_id', $order->id)->get();
        foreach ($tickets as $ticket) {
            $ids = KitchenTicketItem::query()->where('kitchen_ticket_id', $ticket->id)->pluck('order_item_id');
            $statuses = OrderItem::withoutGlobalScopes()->whereIn('id', $ids)->pluck('status');
            $active = $statuses->reject(fn ($status) => $status === 'cancelled');
            $previous = $ticket->status;
            $ticket->status = match (true) {
                $active->isEmpty() => 'cancelled',
                $active->every(fn ($status) => $status === 'served') => 'served',
                $active->every(fn ($status) => in_array($status, ['ready', 'served'], true)) => 'ready',
                $active->contains(fn ($status) => in_array($status, ['preparing', 'ready', 'served'], true)) => 'preparing',
                default => 'new',
            };
            if ($ticket->status === 'preparing' && $previous === 'new') {
                $ticket->started_at ??= now();
            }
            if ($ticket->status === 'ready' && $previous !== 'ready') {
                $ticket->ready_at = now();
            }
            if (! in_array($ticket->status, ['ready', 'served'], true)) {
                $ticket->ready_at = null;
            }
            $ticket->save();
        }
    }

    /** @param  list<int>  $ids */
    private function consumePromotions(array $ids): void
    {
        foreach ($ids as $id) {
            $promotion = Promotion::withoutGlobalScopes()->whereKey($id)->lockForUpdate()->first();
            if (! $promotion) {
                continue;
            }
            if ($promotion->usage_limit !== null && $promotion->used_count >= $promotion->usage_limit) {
                throw new DomainException('That promotion has reached its limit.');
            }
            $promotion->increment('used_count');
        }
    }

    private function history(Order $order, ?string $from, string $to, ?int $userId, ?string $note): void
    {
        OrderStatusHistory::query()->create([
            'order_id' => $order->id,
            'from_status' => $from,
            'to_status' => $to,
            'user_id' => $userId,
            'note' => $note,
        ]);
    }

    private function findIdempotency(int $restaurantId, string $key): ?IdempotencyRecord
    {
        return IdempotencyRecord::withoutGlobalScopes()
            ->where('restaurant_id', $restaurantId)
            ->where('key', $key)
            ->first();
    }

    /** @return array{order: Order, replay: bool} */
    private function replay(IdempotencyRecord $record, string $hash): array
    {
        if ($record->request_hash !== $hash) {
            throw new DomainException('This idempotency key was already used for a different order.', 409);
        }
        if (! $record->resource_id) {
            throw new DomainException('That order is still being saved. Retry shortly.', 409);
        }
        $order = Order::withoutGlobalScopes()->with('items.modifiers')->find($record->resource_id);
        if (! $order) {
            throw new DomainException('The original order could not be reloaded.', 409);
        }

        return ['order' => $order, 'replay' => true];
    }

    /** @param  array<string, mixed>  $input */
    private function requestHash(array $input): string
    {
        $lines = $input['lines'] ?? [];
        foreach ($lines as &$line) {
            if (isset($line['modifier_ids']) && is_array($line['modifier_ids'])) {
                sort($line['modifier_ids']);
            }
            ksort($line);
        }
        unset($line);

        return hash('sha256', (string) json_encode([
            'restaurant_id' => (int) $input['restaurant_id'],
            'branch_id' => (int) $input['branch_id'],
            'channel' => $input['channel'] ?? 'pos',
            'session_id' => $input['session_id'] ?? null,
            'device_id' => $input['device_id'] ?? null,
            'actor_id' => $input['actor_id'] ?? null,
            'lines' => $lines,
            'coupon' => $input['coupon'] ?? null,
            'hold' => (bool) ($input['hold'] ?? false),
            'delivery_fee_minor' => (int) ($input['delivery_fee_minor'] ?? 0),
        ] + (isset($input['fulfillment_details']) ? ['fulfillment' => $input['fulfillment_details']] : [])
            + (isset($input['customer_public_id']) ? ['customer_public_id' => $input['customer_public_id']] : [])));
    }
}
