<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Branch;
use App\Models\CashMovement;
use App\Models\CashRegister;
use App\Models\CashSession;
use App\Models\GiftCard;
use App\Models\IdempotencyRecord;
use App\Models\Invoice;
use App\Models\InvoiceLine;
use App\Models\LedgerEntry;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use App\Support\DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class BillingService
{
    public function __construct(
        private readonly SequenceService $sequences,
        private readonly AuditLogger $audit,
        private readonly TableState $tables,
        private readonly InventoryService $inventory,
        private readonly SettingStore $settings,
        private readonly OrderLoyalty $loyalty,
    ) {}

    public function openForOrder(Order $order, ?User $actor = null, ?string $label = null): Invoice
    {
        return DB::transaction(function () use ($order, $actor, $label) {
            $locked = Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $existing = Invoice::withoutGlobalScopes()
                ->where('order_id', $locked->id)
                ->where('status', '!=', 'void')
                ->first();
            if ($existing) {
                return $existing->load('lines', 'payments');
            }
            if (in_array($locked->status, ['cancelled', 'held'], true)) {
                throw new DomainException('This order cannot be billed yet.');
            }

            $invoice = $this->makeInvoice($locked, $label ?? 'Table', (int) $locked->subtotal_minor, (int) $locked->discount_minor, (int) $locked->service_minor, (int) $locked->tax_minor, (int) $locked->delivery_fee_minor, (int) $locked->total_minor, $locked->items()->where('status', '!=', 'cancelled')->get(), $actor);
            if ((int) $invoice->total_minor === 0) {
                $this->refreshPaid($invoice);
            }

            return $invoice;
        });
    }

    /**
     * @param  list<array<string, mixed>>  $parts
     * @return list<Invoice>
     */
    public function split(Order $order, string $mode, array $parts, ?User $actor = null): array
    {
        return DB::transaction(function () use ($order, $mode, $parts, $actor) {
            $locked = Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $existing = Invoice::withoutGlobalScopes()->where('order_id', $locked->id)->where('status', '!=', 'void')->orderBy('id')->get();
            $signature = hash('sha256', json_encode([$mode, $parts], JSON_THROW_ON_ERROR));
            if ($existing->isNotEmpty() && $existing->every(fn (Invoice $invoice) => ($invoice->snapshot['split_signature'] ?? null) === $signature)) {
                return $existing->all();
            }
            foreach ($existing as $invoice) {
                $this->voidUnpaidInvoice($invoice);
            }

            if (in_array($locked->status, ['cancelled', 'held'], true) || (int) $locked->total_minor < count($parts)) {
                throw new DomainException('This order cannot be split.');
            }

            $items = OrderItem::withoutGlobalScopes()->where('order_id', $locked->id)->where('status', '!=', 'cancelled')->get();
            $groups = $this->groups($locked, $mode, $parts, $items);
            $weights = [];
            foreach ($groups as $index => $group) {
                $weights[$index] = max(1, (int) $group['weight']);
            }
            $subtotals = $this->allocate((int) $locked->subtotal_minor, $weights);
            $discount = $this->allocate((int) $locked->discount_minor, $weights);
            $service = $this->allocate((int) $locked->service_minor, $weights);
            $tax = $this->allocate((int) $locked->tax_minor, $weights);
            $delivery = $this->allocate((int) $locked->delivery_fee_minor, $weights);
            $totals = $this->allocate((int) $locked->total_minor, $weights);
            $invoices = [];
            foreach ($groups as $index => $group) {
                $invoices[] = $this->makeInvoice(
                    $locked,
                    (string) $group['label'],
                    $subtotals[$index],
                    $discount[$index],
                    $service[$index],
                    $tax[$index],
                    $delivery[$index],
                    $totals[$index],
                    $mode === 'by_item' ? $group['items'] : [],
                    $actor,
                    $signature,
                );
            }
            $this->audit->log((int) $locked->restaurant_id, $actor?->id, 'invoice.split', 'order', (int) $locked->id, ['mode' => $mode, 'parts' => count($invoices)]);
            if ($locked->dining_table_id) {
                $this->tables->sync((int) $locked->dining_table_id);
            }

            return $invoices;
        });
    }

    public function voidBill(Order $order, User $actor, string $reason): void
    {
        DB::transaction(function () use ($order, $actor, $reason) {
            $locked = Order::withoutGlobalScopes()->whereKey($order->id)->lockForUpdate()->firstOrFail();
            $invoices = $locked->invoices()->where('status', '!=', 'void')->get();
            foreach ($invoices as $invoice) {
                $this->voidUnpaidInvoice($invoice);
                $this->audit->log((int) $invoice->restaurant_id, $actor->id, 'invoice.voided', 'invoice', (int) $invoice->id, ['reason' => $reason]);
            }
            if ($invoices->isNotEmpty() && $locked->dining_table_id) {
                $this->tables->sync((int) $locked->dining_table_id);
            }
        });
    }

    private function voidUnpaidInvoice(Invoice $invoice): void
    {
        if ($invoice->finalized_at || $invoice->paid_minor > 0
            || $invoice->payments()->whereIn('status', ['verified', 'pending_verification'])->exists()) {
            throw new DomainException('Unresolved or verified payments prevent changes to this bill.');
        }
        $invoice->status = 'void';
        $invoice->voided_at = now();
        $invoice->save();
    }

    public function discardPendingPayment(Payment $payment, User $actor, string $reason): Payment
    {
        $sourceInvoice = Invoice::withoutGlobalScopes()->findOrFail($payment->invoice_id);

        return DB::transaction(function () use ($sourceInvoice, $payment, $actor, $reason) {
            $this->lockInvoiceForSettlement($sourceInvoice);
            $locked = Payment::withoutGlobalScopes()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'discarded') {
                return $locked;
            }
            if ($locked->status !== 'pending_verification') {
                throw new DomainException('Only an unverified payment can be discarded.');
            }
            $locked->status = 'discarded';
            $locked->save();
            $this->audit->log((int) $locked->restaurant_id, $actor->id, 'payment.discarded', 'payment', (int) $locked->id, ['reason' => $reason]);

            return $locked;
        }, 3);
    }

    /** @param  array<string, mixed>  $input */
    public function pay(Invoice $invoice, array $input, User $actor): Payment
    {
        return DB::transaction(function () use ($invoice, $input, $actor) {
            $locked = $this->lockInvoiceForSettlement($invoice);
            $key = isset($input['idempotency_key']) ? (string) $input['idempotency_key'] : null;
            if ($key) {
                $existing = Payment::withoutGlobalScopes()
                    ->where('restaurant_id', $locked->restaurant_id)
                    ->where('idempotency_key', $key)
                    ->first();
                if ($existing) {
                    if ((int) $existing->invoice_id !== (int) $locked->id
                        || (int) $existing->recorded_by !== (int) $actor->id
                        || $existing->method !== $input['method']
                        || (int) $existing->amount_minor !== (int) $input['amount_minor']
                        || (int) $existing->tendered_minor !== (int) ($input['tendered_minor'] ?? 0)
                        || $existing->reference !== ($input['reference'] ?? null)) {
                        throw new DomainException('This idempotency key was already used for a different payment.', 409);
                    }

                    return $existing;
                }
            }
            if ($locked->status === 'void' || $locked->finalized_at) {
                throw new DomainException('This invoice is closed.');
            }

            $method = (string) ($input['method'] ?? '');
            if (! in_array($method, ['cash', 'card', 'debit_card', 'raast', 'bank', 'wallet', 'gift_card', 'account'], true)) {
                throw new DomainException('Unknown payment method.');
            }
            $amount = (int) ($input['amount_minor'] ?? 0);
            $pending = (int) $locked->payments()->where('status', 'pending_verification')->sum('amount_minor');
            $due = (int) $locked->total_minor - (int) $locked->paid_minor - $pending;
            if ($amount < 1 || $amount > $due) {
                throw new DomainException('Payment amount must be between 1 and the balance due.');
            }
            $tendered = isset($input['tendered_minor']) ? (int) $input['tendered_minor'] : null;
            $change = 0;
            if ($method === 'cash') {
                if ($tendered === null || $tendered < $amount) {
                    throw new DomainException('Cash received is less than the amount to record.');
                }
                $change = $tendered - $amount;
                $session = $this->openSession((int) $locked->branch_id, (int) $actor->id);
            } else {
                $session = null;
            }
            if (in_array($method, ['card', 'debit_card', 'raast', 'bank', 'wallet'], true) && empty($input['reference'])) {
                throw new DomainException('A reference is required for this payment method.');
            }

            $gift = null;
            if ($method === 'gift_card') {
                $gift = $this->lockGiftCard((int) $locked->restaurant_id, (string) ($input['code'] ?? ''));
                if ((int) $gift->balance_minor < $amount) {
                    throw new DomainException('Gift card balance is not enough.');
                }
            }

            $immediate = in_array($method, ['cash', 'gift_card'], true) || ($method === 'account' && $actor->hasPermission('payments.verify'));
            $payment = Payment::withoutGlobalScopes()->create([
                'restaurant_id' => $locked->restaurant_id,
                'branch_id' => $locked->branch_id,
                'invoice_id' => $locked->id,
                'cash_session_id' => $session?->id,
                'method' => $method,
                'status' => $immediate ? 'verified' : 'pending_verification',
                'amount_minor' => $amount,
                'tendered_minor' => $tendered,
                'change_minor' => $change,
                'reference' => $input['reference'] ?? null,
                'gift_card_id' => $gift?->id,
                'recorded_by' => $actor->id,
                'verified_by' => $immediate ? $actor->id : null,
                'verified_at' => $immediate ? now() : null,
                'idempotency_key' => $key,
            ]);

            if ($immediate) {
                if ($gift) {
                    $gift->balance_minor = (int) $gift->balance_minor - $amount;
                    $gift->save();
                }
                $this->postPayment($payment, $locked);
                if ($method === 'cash' && $session) {
                    CashMovement::query()->create([
                        'cash_session_id' => $session->id,
                        'type' => 'sale',
                        'amount_minor' => $amount,
                        'payment_id' => $payment->id,
                        'user_id' => $actor->id,
                    ]);
                }
                $this->refreshPaid($locked);
            }
            $this->audit->log((int) $locked->restaurant_id, $actor->id, 'payment.recorded', 'payment', (int) $payment->id, ['method' => $method, 'status' => $payment->status]);

            return $payment->fresh();
        }, 3);
    }

    public function verify(Payment $payment, User $actor): Payment
    {
        $sourceInvoice = Invoice::withoutGlobalScopes()->findOrFail($payment->invoice_id);

        return DB::transaction(function () use ($sourceInvoice, $payment, $actor) {
            $invoice = $this->lockInvoiceForSettlement($sourceInvoice);
            $locked = Payment::withoutGlobalScopes()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'verified') {
                return $locked;
            }
            if ($locked->status !== 'pending_verification' || $invoice->status === 'void' || $invoice->finalized_at) {
                throw new DomainException('This payment cannot be verified.');
            }
            if ($locked->gift_card_id) {
                $gift = GiftCard::withoutGlobalScopes()->whereKey($locked->gift_card_id)->lockForUpdate()->firstOrFail();
                if ((int) $gift->balance_minor < (int) $locked->amount_minor) {
                    throw new DomainException('Gift card balance is not enough.');
                }
                $gift->balance_minor = (int) $gift->balance_minor - (int) $locked->amount_minor;
                $gift->save();
            }
            $locked->status = 'verified';
            $locked->verified_by = $actor->id;
            $locked->verified_at = now();
            $locked->save();
            $this->postPayment($locked, $invoice);
            $this->refreshPaid($invoice);
            $this->audit->log((int) $locked->restaurant_id, $actor->id, 'payment.verified', 'payment', (int) $locked->id, []);

            return $locked;
        }, 3);
    }

    /** @param  array<string, mixed>  $input */
    public function refund(Payment $payment, array $input, User $actor): Refund
    {
        $sourceInvoice = Invoice::withoutGlobalScopes()->findOrFail($payment->invoice_id);

        return DB::transaction(function () use ($sourceInvoice, $payment, $input, $actor) {
            $invoice = $this->lockInvoiceForSettlement($sourceInvoice);
            $locked = Payment::withoutGlobalScopes()->whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $receipt = null;
            if (isset($input['idempotency_key'])) {
                $hash = hash('sha256', json_encode(['refund', $locked->id, $actor->id, $input], JSON_THROW_ON_ERROR));
                $receipt = IdempotencyRecord::withoutGlobalScopes()->firstOrCreate(
                    ['restaurant_id' => $locked->restaurant_id, 'key' => $input['idempotency_key']],
                    ['request_hash' => $hash, 'resource_type' => 'refund'],
                );
                if ($receipt->resource_type !== 'refund' || $receipt->request_hash !== $hash) {
                    throw new DomainException('This idempotency key was already used for a different transaction.', 409);
                }
                if ($receipt->resource_id) {
                    return Refund::withoutGlobalScopes()->findOrFail($receipt->resource_id);
                }
            }

            if ($locked->status !== 'verified') {
                throw new DomainException('Only a verified payment can be refunded.');
            }
            $already = (int) Refund::withoutGlobalScopes()->where('payment_id', $locked->id)->sum('amount_minor');
            $amount = (int) ($input['amount_minor'] ?? 0);
            if ($amount < 1 || $amount > ((int) $locked->amount_minor - $already)) {
                throw new DomainException('Refund amount exceeds the remaining payment.');
            }
            $restore = (bool) ($input['restore_stock'] ?? false);
            if ($restore && $amount !== (int) $locked->amount_minor) {
                throw new DomainException('Stock can be restored only on a full refund of that payment.');
            }
            $cashSession = null;
            if (! empty($input['financial_only'])) {
                if (! $invoice->finalized_at || ! in_array($locked->method, ['cash', 'card', 'debit_card', 'raast', 'bank', 'wallet'], true)) {
                    throw new DomainException('A paid invoice and a cash or manually verified digital payment are required.');
                }
                if ($locked->method === 'cash') {
                    $cashSession = $this->openSession((int) $locked->branch_id, (int) $actor->id);
                    $available = (int) $cashSession->opening_minor + (int) $cashSession->movements()->sum('amount_minor');
                    if ($available < $amount) {
                        throw new DomainException('This register does not have enough recorded cash for the refund.');
                    }
                }
            }
            $refund = Refund::withoutGlobalScopes()->create([
                'restaurant_id' => $locked->restaurant_id,
                'payment_id' => $locked->id,
                'invoice_id' => $invoice->id,
                'amount_minor' => $amount,
                'reason' => mb_substr((string) ($input['reason'] ?? 'Refund'), 0, 255),
                'food_prepared' => (bool) ($input['food_prepared'] ?? true),
                'restore_stock' => $restore,
                'status' => 'posted',
                'created_by' => $actor->id,
                'approved_by' => $actor->id,
            ]);
            $this->postRefund($refund, $locked, $invoice);
            if ($locked->method === 'cash' && ($cashSession || $locked->cash_session_id)) {
                CashMovement::query()->create([
                    'cash_session_id' => $cashSession?->id ?? $locked->cash_session_id,
                    'type' => 'refund',
                    'amount_minor' => -1 * $amount,
                    'payment_id' => $locked->id,
                    'user_id' => $actor->id,
                    'note' => $refund->reason,
                ]);
            }
            if ($restore && $invoice->order_id) {
                $items = OrderItem::withoutGlobalScopes()->where('order_id', $invoice->order_id)->whereNotNull('deducted_at')->get();
                foreach ($items as $item) {
                    $this->inventory->restoreOrderItem($item);
                }
            } elseif (empty($input['financial_only']) && ($input['food_prepared'] ?? true) && $invoice->order_id) {
                $items = OrderItem::withoutGlobalScopes()->where('order_id', $invoice->order_id)->whereNotNull('deducted_at')->get();
                foreach ($items as $item) {
                    $this->inventory->acknowledgeWaste($item);
                }
            }
            $this->audit->log((int) $locked->restaurant_id, $actor->id, 'payment.refunded', 'refund', (int) $refund->id, ['amount_minor' => $amount]);

            $receipt?->update(['resource_id' => $refund->id]);

            return $refund;
        }, 3);
    }

    public function openRegister(int $restaurantId, int $branchId, int $registerId, User $user, int $opening): CashSession
    {
        return DB::transaction(function () use ($restaurantId, $branchId, $registerId, $user, $opening) {
            $operator = User::query()->whereKey($user->id)->lockForUpdate()->firstOrFail();
            if (! $operator->is_active || (int) $operator->branch_id !== $branchId || (int) $operator->restaurant_id !== $restaurantId) {
                throw new DomainException('Staff access or branch assignment changed.', 403);
            }
            $register = CashRegister::withoutGlobalScopes()->whereKey($registerId)->where('restaurant_id', $restaurantId)
                ->where('branch_id', $branchId)->where('is_active', true)->lockForUpdate()->first();
            if (! $register) {
                throw new DomainException('Cash register was not found.', 404);
            }

            // Take the first consistent read after both locks so competing openings see the committed shift.
            if (CashSession::withoutGlobalScopes()->where('branch_id', $branchId)->where('user_id', $user->id)->where('status', 'open')->exists()) {
                throw new DomainException('Close your active cash register before opening another.', 409);
            }
            $open = CashSession::withoutGlobalScopes()->where('cash_register_id', $register->id)->where('status', 'open')->exists();
            if ($open) {
                throw new DomainException('This register already has an open shift.', 409);
            }

            return CashSession::withoutGlobalScopes()->create([
                'restaurant_id' => $restaurantId,
                'branch_id' => $branchId,
                'cash_register_id' => $register->id,
                'user_id' => $user->id,
                'status' => 'open',
                'opening_minor' => $opening,
                'opened_at' => now(),
            ]);
        }, 3);
    }

    public function closeRegister(CashSession $session, int $actual, ?string $notes = null): CashSession
    {
        return DB::transaction(function () use ($session, $actual, $notes) {
            $locked = CashSession::withoutGlobalScopes()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'open') {
                if ((int) $locked->actual_minor === $actual && $locked->notes === $notes) {
                    return $locked;
                }
                throw new DomainException('This shift is already closed.', 409);
            }
            $movements = (int) CashMovement::query()->where('cash_session_id', $locked->id)->sum('amount_minor');
            $expected = (int) $locked->opening_minor + $movements;
            $locked->expected_minor = $expected;
            $locked->actual_minor = $actual;
            $locked->variance_minor = $actual - $expected;
            $locked->status = 'closed';
            $locked->closed_at = now();
            $locked->notes = $notes;
            $locked->save();

            return $locked;
        });
    }

    public function adjustRegister(CashSession $session, User $user, int $amount, string $reason, string $key): CashMovement
    {
        return DB::transaction(function () use ($session, $user, $amount, $reason, $key) {
            $locked = CashSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            $existing = $locked->movements()->where('idempotency_key', $key)->first();
            if ($existing) {
                if ((int) $existing->amount_minor !== $amount || $existing->note !== $reason) {
                    throw new DomainException('This adjustment was already submitted with different details.', 409);
                }

                return $existing;
            }
            if ($locked->status !== 'open') {
                throw new DomainException('The register is closed.', 409);
            }
            $balance = (int) $locked->opening_minor + (int) $locked->movements()->sum('amount_minor');
            if ($balance + $amount < 0) {
                throw new DomainException('This withdrawal exceeds the expected drawer balance.');
            }
            $movement = $locked->movements()->create([
                'type' => $amount > 0 ? 'adjustment_in' : 'adjustment_out',
                'amount_minor' => $amount,
                'note' => $reason,
                'user_id' => $user->id,
                'idempotency_key' => $key,
            ]);
            $this->audit->log($user->restaurant_id, $user->id, 'register.adjusted', CashSession::class, $locked->id, [
                'amount_minor' => $amount, 'movement_id' => $movement->id,
            ]);

            return $movement;
        }, 3);
    }

    public function reviewRegisterVariance(CashSession $session, User $reviewer, string $note): void
    {
        DB::transaction(function () use ($session, $reviewer, $note) {
            $locked = CashSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ((int) $locked->user_id === $reviewer->id) {
                throw new DomainException('A different staff member must review this variance.', 403);
            }
            if ($locked->status !== 'closed' || (int) $locked->variance_minor === 0) {
                throw new DomainException('There is no variance to review.');
            }
            if ($locked->variance_reviewed_at) {
                if ((int) $locked->variance_reviewed_by === $reviewer->id && $locked->variance_review_note === $note) {
                    return;
                }
                throw new DomainException('This variance has already been reviewed.', 409);
            }
            $locked->update([
                'variance_reviewed_by' => $reviewer->id,
                'variance_reviewed_at' => now(),
                'variance_review_note' => $note,
            ]);
            $this->audit->log($reviewer->restaurant_id, $reviewer->id, 'register.variance.approved', CashSession::class, $locked->id, [
                'variance_minor' => $locked->variance_minor,
            ]);
        }, 3);
    }

    /** @param  iterable<int, OrderItem>  $items */
    private function makeInvoice(Order $order, string $label, int $subtotal, int $discount, int $service, int $tax, int $delivery, int $total, iterable $items, ?User $actor, ?string $splitSignature = null): Invoice
    {
        $this->sequences->ensure((int) $order->branch_id, 'invoice');
        $prefix = (string) ($this->settings->get('invoice_prefix', (int) $order->restaurant_id, (int) $order->branch_id) ?: 'INV');
        $branchCode = Branch::withoutGlobalScopes()->whereKey($order->branch_id)->value('code') ?? 'BR';
        $number = $prefix.'-'.$branchCode.'-'.str_pad((string) $this->sequences->next((int) $order->branch_id, 'invoice'), 5, '0', STR_PAD_LEFT);
        $invoice = Invoice::withoutGlobalScopes()->create([
            'restaurant_id' => $order->restaurant_id,
            'branch_id' => $order->branch_id,
            'order_id' => $order->id,
            'public_id' => (string) Str::uuid(),
            'number' => $number,
            'status' => 'open',
            'party_label' => $label,
            'subtotal_minor' => $subtotal,
            'discount_minor' => $discount,
            'service_minor' => $service,
            'tax_minor' => $tax,
            'delivery_fee_minor' => $delivery,
            'total_minor' => $total,
            'paid_minor' => 0,
            'prices_include_tax' => $order->prices_include_tax,
            'tax_bps' => $order->tax_bps,
            'snapshot' => ['split_signature' => $splitSignature, 'fiscal_status' => $this->settings->get('fiscal_endpoint', (int) $order->restaurant_id) ? 'pending' : 'not_configured'],
            'created_by' => $actor?->id,
        ]);
        foreach ($items as $item) {
            InvoiceLine::query()->create([
                'invoice_id' => $invoice->id,
                'order_item_id' => $item->id,
                'description' => $item->name_snapshot,
                'qty' => $item->qty,
                'unit_price_minor' => $item->unit_price_minor,
                'line_total_minor' => $item->line_total_minor,
            ]);
        }

        return $invoice->load('lines');
    }

    private function lockInvoiceForSettlement(Invoice $invoice): Invoice
    {
        if ($invoice->order_id !== null) {
            Order::withoutGlobalScopes()->whereKey($invoice->order_id)->lockForUpdate()->firstOrFail();
        }

        return Invoice::withoutGlobalScopes()->whereKey($invoice->id)->lockForUpdate()->firstOrFail();
    }

    private function refreshPaid(Invoice $invoice): void
    {
        $paid = (int) Payment::withoutGlobalScopes()->where('invoice_id', $invoice->id)->where('status', 'verified')->sum('amount_minor');
        if ($paid > (int) $invoice->total_minor) {
            throw new DomainException('Verified payments exceed the invoice total.');
        }
        $invoice->paid_minor = $paid;
        if ($paid >= (int) $invoice->total_minor && (int) $invoice->total_minor >= 0) {
            $invoice->status = 'paid';
            $invoice->finalized_at = $invoice->finalized_at ?: now();
            $order = Order::withoutGlobalScopes()->find($invoice->order_id);
            if ($order && $order->status === 'served'
                && ! $order->invoices()->whereKeyNot($invoice->id)->whereIn('status', ['open', 'partial'])->exists()) {
                $order->status = 'completed';
                $order->save();
            }
        } elseif ($paid > 0) {
            $invoice->status = 'partial';
        }
        $invoice->save();
        if ($invoice->order_id) {
            $tableId = Order::withoutGlobalScopes()->whereKey($invoice->order_id)->value('dining_table_id');
            if ($tableId) {
                $this->tables->sync((int) $tableId);
            }
        }
    }

    private function postPayment(Payment $payment, Invoice $invoice): void
    {
        if (LedgerEntry::withoutGlobalScopes()->where('payment_id', $payment->id)->exists()) {
            return;
        }
        $amount = (int) $payment->amount_minor;
        $charges = [
            'tax' => (int) $invoice->tax_minor,
            'service' => (int) $invoice->service_minor,
            'delivery' => (int) $invoice->delivery_fee_minor,
        ];
        $charges['revenue'] = max(0, (int) $invoice->total_minor - array_sum($charges));
        $posted = LedgerEntry::withoutGlobalScopes()->where('invoice_id', $invoice->id)->where('direction', 'credit')
            ->whereNotNull('payment_id')->whereNull('refund_id')->whereIn('account', array_keys($charges))
            ->selectRaw('account, SUM(amount_minor) AS total')->groupBy('account')->pluck('total', 'account');
        $remaining = [];
        foreach ($charges as $account => $charge) {
            $remaining[$account] = max(0, $charge - (int) $posted->get($account));
        }
        $parts = $this->allocate($amount, $remaining);
        $this->entry($invoice, $payment->id, null, $this->account((string) $payment->method), 'debit', $amount, 'Payment '.$payment->method);
        foreach ($parts as $account => $part) {
            if ($part > 0) {
                $this->entry($invoice, $payment->id, null, $account, 'credit', $part, $account);
            }
        }
        $this->loyalty->reconcile($invoice);
    }

    private function postRefund(Refund $refund, Payment $payment, Invoice $invoice): void
    {
        $amount = (int) $refund->amount_minor;
        $remaining = LedgerEntry::withoutGlobalScopes()->where('payment_id', $payment->id)
            ->whereIn('account', ['tax', 'service', 'delivery', 'revenue'])
            ->selectRaw("account, SUM(CASE WHEN direction = 'credit' THEN CAST(amount_minor AS SIGNED INTEGER) ELSE -CAST(amount_minor AS SIGNED INTEGER) END) AS balance")
            ->groupBy('account')->orderBy('account')->pluck('balance', 'account')
            ->map(fn ($balance) => (int) $balance)->all();
        if (array_sum($remaining) < $amount || min($remaining) < 0) {
            throw new DomainException('The original payment ledger needs reconciliation before refunding.');
        }
        $this->entry($invoice, $payment->id, $refund->id, $this->account((string) $payment->method), 'credit', $amount, 'Refund');
        foreach ($this->allocate($amount, $remaining) as $account => $part) {
            if ($part > 0) {
                $this->entry($invoice, $payment->id, $refund->id, $account, 'debit', $part, 'Reversal');
            }
        }
        $this->loyalty->reconcile($invoice);
    }

    private function entry(Invoice $invoice, ?int $paymentId, ?int $refundId, string $account, string $direction, int $amount, string $memo): void
    {
        LedgerEntry::withoutGlobalScopes()->create([
            'restaurant_id' => $invoice->restaurant_id,
            'branch_id' => $invoice->branch_id,
            'invoice_id' => $invoice->id,
            'payment_id' => $paymentId,
            'refund_id' => $refundId,
            'account' => $account,
            'direction' => $direction,
            'amount_minor' => $amount,
            'memo' => $memo,
        ]);
    }

    private function account(string $method): string
    {
        return match ($method) {
            'cash' => 'cash',
            'card', 'debit_card' => 'card',
            'raast' => 'raast',
            'bank' => 'bank',
            'wallet' => 'wallet',
            'gift_card' => 'voucher',
            'account' => 'receivable',
            default => 'cash',
        };
    }

    private function openSession(int $branchId, int $userId): CashSession
    {
        $session = CashSession::withoutGlobalScopes()
            ->where('branch_id', $branchId)
            ->where('user_id', $userId)
            ->where('status', 'open')
            ->orderBy('id')
            ->lockForUpdate()
            ->first();
        if (! $session) {
            throw new DomainException('Open a cash register before recording cash.');
        }

        return $session;
    }

    private function lockGiftCard(int $restaurantId, string $code): GiftCard
    {
        $card = GiftCard::withoutGlobalScopes()
            ->where('restaurant_id', $restaurantId)
            ->where('code_hash', hash('sha256', strtoupper(trim($code))))
            ->lockForUpdate()
            ->first();
        if (! $card || ! $card->is_active) {
            throw new DomainException('Gift card was not found.');
        }
        if ($card->expires_at && $card->expires_at->isPast()) {
            throw new DomainException('Gift card has expired.');
        }

        return $card;
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     * @param  list<array<string, mixed>>  $parts
     * @return array<int, array{label: string, weight: int, items: Collection<int, OrderItem>}>
     */
    private function groups(Order $order, string $mode, array $parts, $items): array
    {
        if (count($parts) < 2) {
            throw new DomainException('A split needs at least two parties.');
        }

        if ($mode === 'by_item') {
            $claimed = [];
            $groups = [];
            foreach ($parts as $index => $part) {
                $ids = array_map('intval', $part['item_ids'] ?? []);
                $selected = $items->whereIn('id', $ids)->values();
                if ($selected->count() !== count($ids)) {
                    throw new DomainException('One or more items are not on this order.');
                }
                foreach ($ids as $id) {
                    if (isset($claimed[$id])) {
                        throw new DomainException('Each item can belong to only one part of the split.');
                    }
                    $claimed[$id] = true;
                }
                $groups[$index] = [
                    'label' => (string) ($part['label'] ?? 'Guest '.($index + 1)),
                    'weight' => max(1, (int) $selected->sum('line_total_minor')),
                    'items' => $selected,
                ];
            }
            if (count($claimed) !== $items->count()) {
                throw new DomainException('Every item must be assigned when splitting by item.');
            }

            return $groups;
        }

        if ($mode === 'by_amount') {
            $sum = 0;
            $groups = [];
            foreach ($parts as $index => $part) {
                $amount = (int) ($part['amount_minor'] ?? 0);
                if ($amount < 1) {
                    throw new DomainException('Each split amount must be positive.');
                }
                $sum += $amount;
                $groups[$index] = [
                    'label' => (string) ($part['label'] ?? 'Guest '.($index + 1)),
                    'weight' => $amount,
                    'items' => $items,
                ];
            }
            if ($sum !== (int) $order->total_minor) {
                throw new DomainException('Split amounts must add up to the order total.');
            }

            return $groups;
        }

        if ($mode === 'by_person') {
            $groups = [];
            foreach ($parts as $index => $part) {
                $groups[$index] = [
                    'label' => (string) ($part['label'] ?? 'Guest '.($index + 1)),
                    'weight' => 1,
                    'items' => $items,
                ];
            }

            return $groups;
        }

        throw new DomainException('Unknown split mode.');
    }

    /** @template TKey of array-key
     *
     * @param  array<TKey, int>  $weights
     * @return array<TKey, int>
     */
    private function allocate(int $amount, array $weights): array
    {
        $sum = array_sum($weights);
        $out = [];
        $remainders = [];
        foreach ($weights as $key => $weight) {
            $weighted = $amount * $weight;
            $out[$key] = intdiv($weighted, $sum);
            $remainders[$key] = $weighted % $sum;
        }
        arsort($remainders);
        $left = $amount - array_sum($out);
        foreach (array_slice(array_keys($remainders), 0, $left) as $key) {
            $out[$key]++;
        }

        return $out;
    }
}
