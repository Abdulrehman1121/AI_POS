<?php

use App\Models\KitchenStation;
use App\Models\KitchenTicket;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/staff/reports/kitchen', function (Request $request) use ($staff, $scope, $businessDay) {
    $user = $staff($request, 'kitchen.view');
    $data = $request->validate(['date' => 'sometimes|date_format:Y-m-d', 'station_id' => 'sometimes|integer|min:1']);
    $day = $businessDay($user, $data['date'] ?? null);
    $stations = $scope(KitchenStation::class, $user)->orderBy('name');
    if (isset($data['station_id'])) {
        $stations->findOrFail($data['station_id']);
        $stations->whereKey($data['station_id']);
    }
    $rows = $stations->get()->mapWithKeys(fn (KitchenStation $station) => [$station->id => [
        'station' => $station->name, 'tickets' => 0, 'completed' => 0, 'cancelled' => 0,
        'started_samples' => 0, 'ready_samples' => 0, 'queue_seconds' => 0, 'turnaround_seconds' => 0,
    ]])->all();
    $tickets = $scope(KitchenTicket::class, $user)->whereIn('station_id', array_keys($rows))
        ->where('created_at', '>=', $day->copy()->setTimezone(config('app.timezone')))
        ->where('created_at', '<', $day->copy()->addDay()->setTimezone(config('app.timezone')));
    foreach ($tickets->lazyById(500) as $ticket) {
        $row = &$rows[$ticket->station_id];
        $row['tickets']++;
        if ($ticket->status === 'cancelled') {
            $row['cancelled']++;

            continue;
        }
        if ($ticket->started_at !== null) {
            $row['started_samples']++;
            $row['queue_seconds'] += max(0, $ticket->started_at->timestamp - $ticket->created_at->timestamp);
        }
        if (in_array($ticket->status, ['ready', 'served'], true)) {
            $row['completed']++;
            if ($ticket->ready_at !== null) {
                $row['ready_samples']++;
                $row['turnaround_seconds'] += max(0, $ticket->ready_at->timestamp - $ticket->created_at->timestamp);
            }
        }
    }
    unset($row);
    foreach ($rows as &$row) {
        $row['average_queue_seconds'] = $row['started_samples'] ? (int) round($row['queue_seconds'] / $row['started_samples']) : null;
        $row['average_turnaround_seconds'] = $row['ready_samples'] ? (int) round($row['turnaround_seconds'] / $row['ready_samples']) : null;
        unset($row['queue_seconds'], $row['turnaround_seconds']);
    }
    unset($row);

    return ['date' => $day->toDateString(), 'timezone' => $day->getTimezone()->getName(), 'stations' => array_values($rows)];
});
