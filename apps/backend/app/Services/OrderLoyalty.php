<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\LedgerEntry;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyTransaction;
use App\Models\Order;

final class OrderLoyalty
{
    /** Settlement holds the order lock while posting ledger rows and reconciling the award. */
    public function reconcile(Invoice $invoice): void
    {
        if ($invoice->order_id === null) {
            return;
        }
        $order = Order::query()->where('restaurant_id', $invoice->restaurant_id)->findOrFail($invoice->order_id);
        if (! $order->customer_id || ! $order->loyalty_rate) {
            return;
        }

        $customer = Customer::query()->where('restaurant_id', $order->restaurant_id)->lockForUpdate()->find($order->customer_id);
        if (! $customer) {
            return;
        }
        $netRevenue = (int) LedgerEntry::query()->where('restaurant_id', $order->restaurant_id)->where('branch_id', $order->branch_id)
            ->whereIn('invoice_id', $order->invoices()->select('id'))->where('account', 'revenue')
            ->selectRaw("SUM(CASE WHEN direction = 'credit' THEN CAST(amount_minor AS SIGNED INTEGER) ELSE -CAST(amount_minor AS SIGNED INTEGER) END) AS net")
            ->value('net');
        $earned = intdiv(max(0, $netRevenue) * (int) $order->loyalty_rate, 10000);
        $account = LoyaltyAccount::query()->where('restaurant_id', $order->restaurant_id)->where('customer_id', $customer->id)->lockForUpdate()->first();
        $prior = $account ? (int) LoyaltyTransaction::query()->where('restaurant_id', $order->restaurant_id)
            ->where('loyalty_account_id', $account->id)->where('reference_id', $order->id)
            ->whereIn('reason', ['order_award', 'order_refund'])->sum('points') : 0;
        $change = $earned - $prior;
        if ($change === 0) {
            return;
        }
        $account ??= LoyaltyAccount::query()->create(['restaurant_id' => $order->restaurant_id, 'customer_id' => $customer->id]);
        $balance = (int) $account->points_balance + $change;
        LoyaltyTransaction::query()->create([
            'restaurant_id' => $order->restaurant_id, 'loyalty_account_id' => $account->id,
            'reference_id' => $order->id, 'points' => $change, 'reason' => $change > 0 ? 'order_award' : 'order_refund',
        ]);
        $account->update(['points_balance' => $balance]);
    }
}
