<?php

use App\Models\Restaurant;
use App\Models\User;
use App\Models\WorkShift;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

$shiftTimezone = fn (User $user) => Restaurant::query()->whereKey($user->restaurant_id)->value('timezone') ?: 'UTC';

Route::get('/staff/shifts', function (Request $request) use ($staff, $scope, $shiftTimezone) {
    $user = $staff($request, 'attendance.self');
    $query = $scope(WorkShift::class, $user)->whereNull('cancelled_at')->where('ends_at', '>', now())->orderBy('starts_at')->orderBy('id');
    $manager = $user->hasPermission('staff.manage');

    return [
        'timezone' => $shiftTimezone($user),
        'mine' => (clone $query)->where('user_id', $user->id)->limit(50)->get(),
        'branch' => $manager ? $query->with('employee:id,name')->limit(100)->get() : [],
        'employees' => $manager ? $scope(User::class, $user)->where('is_active', true)
            ->whereHas('role', fn ($roles) => $roles->whereHas('permissions', fn ($permissions) => $permissions->where('permissions.slug', 'attendance.self')))
            ->orderBy('name')->get(['id', 'name']) : [],
    ];
});

Route::post('/staff/shifts/{id?}', function (Request $request, AuditLogger $audit, ?int $id = null) use ($staff, $scope, $shiftTimezone) {
    $user = $staff($request, 'staff.manage');
    $current = $id === null ? null : $scope(WorkShift::class, $user)->findOrFail($id);
    $data = $request->validate([
        'staff_id' => $current ? 'prohibited' : 'required|integer|min:1',
        'idempotency_key' => $current ? 'prohibited' : 'required|uuid',
        'previous_start' => $current ? 'required|integer' : 'prohibited',
        'previous_end' => $current ? 'required|integer' : 'prohibited',
        'starts_at' => 'required|date_format:Y-m-d\TH:i',
        'ends_at' => 'required|date_format:Y-m-d\TH:i',
    ]);
    $timezone = $shiftTimezone($user);
    $start = Carbon::createFromFormat('!Y-m-d\TH:i', $data['starts_at'], $timezone);
    $end = Carbon::createFromFormat('!Y-m-d\TH:i', $data['ends_at'], $timezone);
    abort_if($start->format('Y-m-d\TH:i') !== $data['starts_at'] || $end->format('Y-m-d\TH:i') !== $data['ends_at']
        || $end->lessThanOrEqualTo($start), 422, 'Enter valid shift times with the end after the start.');
    $start->setTimezone(config('app.timezone'));
    $end->setTimezone(config('app.timezone'));

    return DB::transaction(function () use ($user, $scope, $data, $start, $end, $current, $audit) {
        $manager = $scope(User::class, $user)->where('is_active', true);
        $employee = $manager->lockForUpdate()->findOrFail($current?->user_id ?? $data['staff_id']);
        abort_unless($employee->hasPermission('attendance.self'), 422, 'Choose an employee who can record attendance.');
        $shifts = $scope(WorkShift::class, $user)->where('user_id', $employee->id);
        $key = isset($data['idempotency_key']) ? strtolower($data['idempotency_key']) : null;
        $hash = hash('sha256', $start->toIso8601String().'|'.$end->toIso8601String());
        if ($key !== null && ($previous = (clone $shifts)->where('request_key', $key)->first())) {
            abort_unless(hash_equals((string) $previous->request_hash, $hash), 409, 'This shift was already submitted with different details.');

            return $previous;
        }
        $locked = $current ? (clone $shifts)->lockForUpdate()->findOrFail($current->id) : null;
        if ($locked) {
            abort_if($locked->cancelled_at !== null, 409, 'This shift was cancelled.');
            if ($start->equalTo($locked->starts_at) && $end->equalTo($locked->ends_at)) {
                return $locked;
            }
            abort_if((int) $data['previous_start'] !== $locked->starts_at->timestamp || (int) $data['previous_end'] !== $locked->ends_at->timestamp,
                409, 'This shift has changed. Refresh the schedule.');
        }
        abort_if($start->lessThanOrEqualTo(now()) || $locked?->starts_at->lessThanOrEqualTo(now()),
            422, 'Only future shifts can be scheduled or changed.');
        $overlap = (clone $shifts)->whereNull('cancelled_at')->where('starts_at', '<', $end)->where('ends_at', '>', $start);
        if ($locked) {
            $overlap->whereKeyNot($locked->id);
        }
        abort_if($overlap->exists(), 422, 'This employee already has a shift that overlaps these times.');
        $times = ['starts_at' => $start, 'ends_at' => $end];
        if ($locked) {
            $locked->update($times);
            $shift = $locked;
        } else {
            $shift = $shifts->create($times + [
                'restaurant_id' => $user->restaurant_id, 'branch_id' => $user->branch_id, 'user_id' => $employee->id,
                'role_name' => $employee->role?->slug, 'request_key' => $key, 'request_hash' => $hash,
            ]);
        }
        $audit->log($user->restaurant_id, $user->id, 'staff.shift_saved', 'work_shift', $shift->id, ['employee_id' => $employee->id]);

        return $shift;
    }, 3);
});

Route::post('/staff/shifts/{id}/cancel', function (Request $request, int $id, AuditLogger $audit) use ($staff, $scope) {
    $user = $staff($request, 'staff.manage');
    $query = $scope(WorkShift::class, $user);
    $shift = (clone $query)->findOrFail($id);
    DB::transaction(function () use ($query, $shift, $user, $audit) {
        User::withTrashed()->lockForUpdate()->findOrFail($shift->user_id);
        $locked = $query->lockForUpdate()->findOrFail($shift->id);
        if ($locked->cancelled_at === null) {
            abort_if($locked->starts_at->lessThanOrEqualTo(now()), 422, 'Only future shifts can be cancelled.');
            $locked->update(['cancelled_at' => now()]);
            $audit->log($user->restaurant_id, $user->id, 'staff.shift_cancelled', 'work_shift', $locked->id);
        }
    }, 3);

    return response()->noContent();
});
