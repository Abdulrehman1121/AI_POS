<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\Restaurant;
use App\Models\ServiceRequest;
use App\Models\TableSession;
use Illuminate\Support\Facades\DB;

final class ServiceEscalation
{
    public function __construct(private readonly NotificationService $notifications) {}

    public function scan(): int
    {
        $cutoff = now()->subMinutes(5);
        $overdue = ServiceRequest::query()->whereIn('status', ['open', 'accepted'])
            ->whereNull('escalated_at')->where('created_at', '<=', $cutoff)
            ->whereIn('table_session_id', TableSession::query()->select('id')->where('status', 'open')
                ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now())));
        $created = 0;
        foreach ((clone $overdue)->select('id')->lazyById(250) as $candidate) {
            $created += (int) DB::transaction(function () use ($candidate, $overdue) {
                $request = (clone $overdue)->lockForUpdate()->find($candidate->id);
                if (! $request) {
                    return false;
                }
                $active = Branch::query()->whereKey($request->branch_id)->where('restaurant_id', $request->restaurant_id)
                    ->where('is_active', true)->exists()
                    && Restaurant::query()->whereKey($request->restaurant_id)->where('status', 'active')->exists()
                    && TableSession::query()->whereKey($request->table_session_id)->where('branch_id', $request->branch_id)
                        ->where('status', 'open')->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))->exists();
                if (! $active) {
                    return false;
                }
                $table = DiningTable::query()->whereKey($request->dining_table_id)->value('name');
                $this->notifications->send($request->restaurant_id, $request->branch_id, 'service.overdue',
                    ucfirst($request->type).' request overdue', $table, 'critical', 'branch_manager',
                    ['service_request_id' => $request->id]);
                $request->update(['escalated_at' => now()]);

                return true;
            }, 3);
        }

        return $created;
    }
}
