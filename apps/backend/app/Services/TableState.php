<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DiningTable;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\ServiceRequest;
use App\Models\TableSession;

final class TableState
{
    public function sync(int $tableId): void
    {
        $table = DiningTable::withoutGlobalScopes()->find($tableId);
        if (! $table) {
            return;
        }

        $session = TableSession::withoutGlobalScopes()
            ->where('dining_table_id', $table->id)
            ->where('status', 'open')
            ->latest('id')
            ->first();

        if (! $session) {
            if (! in_array($table->occupancy, ['out_of_service', 'cleaning', 'reserved'], true)) {
                $table->occupancy = 'available';
            }
            $table->order_state = 'none';
            $table->payment_state = 'none';
            $table->save();

            return;
        }

        if (! in_array($table->occupancy, ['out_of_service', 'cleaning'], true)) {
            $table->occupancy = 'occupied';
        }

        $items = Order::withoutGlobalScopes()
            ->where('table_session_id', $session->id)
            ->whereNotIn('status', ['cancelled', 'held'])
            ->with('items')
            ->get()
            ->flatMap->items
            ->where('status', '!=', 'cancelled');

        $states = $items->pluck('status');
        $table->order_state = match (true) {
            $states->contains('preparing'), $states->contains('accepted') => 'preparing',
            $states->contains('pending') => 'pending',
            $states->contains('ready') => 'ready',
            $states->contains('served') => 'served',
            default => 'none',
        };

        $orderIds = Order::withoutGlobalScopes()->where('table_session_id', $session->id)->pluck('id');
        $invoices = Invoice::withoutGlobalScopes()->whereIn('order_id', $orderIds)->where('status', '!=', 'void')->get();
        $billOpen = ServiceRequest::withoutGlobalScopes()
            ->where('table_session_id', $session->id)
            ->where('type', 'bill')
            ->whereIn('status', ['open', 'accepted'])
            ->exists();
        $due = $invoices->sum(fn (Invoice $invoice) => (int) $invoice->total_minor - (int) $invoice->paid_minor);
        $table->payment_state = match (true) {
            $invoices->isNotEmpty() && $due <= 0 => 'paid',
            $invoices->contains(fn (Invoice $invoice) => $invoice->paid_minor > 0 && $invoice->paid_minor < $invoice->total_minor) => 'partial',
            $invoices->isNotEmpty() => 'pending',
            $billOpen => 'requested',
            default => 'none',
        };
        $table->save();
    }
}
