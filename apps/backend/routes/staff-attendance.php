<?php

use App\Models\AttendanceRecord;
use App\Models\Restaurant;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/staff/attendance', function (Request $request) use ($staff, $scope) {
    $user = $staff($request, 'attendance.self');
    $records = $scope(AttendanceRecord::class, $user)->where('kind', 'work');
    $own = (clone $records)->where('user_id', $user->id);

    return [
        'timezone' => Restaurant::query()->whereKey($user->restaurant_id)->value('timezone') ?: 'UTC',
        'open' => (clone $own)->whereNull('ended_at')->latest('id')->first(),
        'history' => $own->whereNotNull('ended_at')->latest('id')->limit(30)->get(),
        'branch' => $user->hasPermission('staff.manage')
            ? $records->with('employee:id,name')->orderByRaw('CASE WHEN ended_at IS NULL THEN 0 ELSE 1 END')->latest('id')->limit(50)->get()
            : [],
    ];
});

Route::post('/staff/attendance/clock-in', function (Request $request, AuditLogger $audit) use ($staff, $scope) {
    $user = $staff($request, 'attendance.self');
    $key = strtolower($request->validate(['idempotency_key' => 'required|uuid'])['idempotency_key']);

    return DB::transaction(function () use ($user, $scope, $key, $audit) {
        $locked = User::query()->lockForUpdate()->findOrFail($user->id);
        abort_unless($locked->is_active && $locked->branch_id === $user->branch_id, 403);
        $records = AttendanceRecord::query()->where('user_id', $user->id)->where('kind', 'work');
        $existing = (clone $records)->where('clock_key', $key)->first();
        if ($existing) {
            abort_unless($existing->branch_id === $user->branch_id && $existing->restaurant_id === $user->restaurant_id, 409);

            return $existing;
        }
        abort_if($records->whereNull('ended_at')->exists(), 409, 'Clock out of your existing shift first.');
        $record = $scope(AttendanceRecord::class, $user)->create([
            'restaurant_id' => $user->restaurant_id, 'branch_id' => $user->branch_id,
            'user_id' => $user->id, 'kind' => 'work', 'started_at' => now(), 'clock_key' => $key,
        ]);
        $audit->log((int) $user->restaurant_id, (int) $user->id, 'attendance.clocked_in', 'attendance_record', $record->id);

        return $record;
    }, 3);
});

Route::post('/staff/attendance/{id}/clock-out', function (Request $request, int $id, AuditLogger $audit) use ($staff, $scope) {
    $user = $staff($request, 'attendance.self');
    $reason = $request->validate(['reason' => 'sometimes|required|string|max:250'])['reason'] ?? null;

    return DB::transaction(function () use ($user, $scope, $id, $reason, $audit) {
        $record = $scope(AttendanceRecord::class, $user)->where('kind', 'work')->lockForUpdate()->findOrFail($id);
        if ((int) $record->user_id !== (int) $user->id) {
            abort_unless($user->hasPermission('staff.manage'), 404);
            abort_if($reason === null, 422, 'Enter a reason to close another employee’s shift.');
        }
        if ($record->ended_at === null) {
            $record->update(['ended_at' => now()]);
            $audit->log((int) $user->restaurant_id, (int) $user->id, 'attendance.clocked_out', 'attendance_record', $record->id,
                ['employee_id' => $record->user_id, 'reason' => $reason]);
        }

        return $record;
    }, 3);
});
