<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\DiningTable;
use App\Models\Invoice;
use App\Models\JoinRequest;
use App\Models\Order;
use App\Models\Reservation;
use App\Models\Restaurant;
use App\Models\ServiceRequest;
use App\Models\SessionDevice;
use App\Models\TableSession;
use App\Support\DomainException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

final class TableSessionService
{
    public function __construct(
        private readonly SettingStore $settings,
        private readonly TableState $tables,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array{session: TableSession, token: string, pin: string} */
    public function open(DiningTable $table, ?int $userId, int $guests = 1, bool $staff = false, ?int $reservationId = null): array
    {
        return DB::transaction(function () use ($table, $userId, $guests, $staff, $reservationId) {
            $locked = DiningTable::withoutGlobalScopes()->whereKey($table->id)->lockForUpdate()->firstOrFail();
            $open = TableSession::withoutGlobalScopes()
                ->where('dining_table_id', $locked->id)
                ->where('status', 'open')
                ->lockForUpdate()
                ->first();
            if ($open) {
                throw new DomainException('This table already has an open session.', 409);
            }
            if (! $staff && ! $this->settings->get('allow_guest_session', (int) $locked->restaurant_id, (int) $locked->branch_id)) {
                throw new DomainException('Ask a member of staff to open this table.', 403);
            }
            if (! in_array($locked->occupancy, ['available', 'reserved'], true)) {
                throw new DomainException('This table is not ready to seat.');
            }

            $booking = Reservation::query()->where('dining_table_id', $locked->id)->where('status', 'booked')
                ->where('starts_at', '<=', now()->addMinutes(15))->where('ends_at', '>', now());
            if ($reservationId === null && $booking->exists()) {
                throw new DomainException('This table is held for a reservation.', 409);
            }

            $pin = (string) random_int(1000, 9999);
            $minutes = max(15, (int) $this->settings->get('session_minutes', (int) $locked->restaurant_id, (int) $locked->branch_id));
            $session = TableSession::withoutGlobalScopes()->create([
                'restaurant_id' => $locked->restaurant_id,
                'branch_id' => $locked->branch_id,
                'dining_table_id' => $locked->id,
                'public_id' => (string) Str::uuid(),
                'status' => 'open',
                'pin_hash' => Hash::make($pin),
                'guest_count' => max(1, $guests),
                'adults' => max(1, $guests),
                'opened_by' => $userId,
                'opened_at' => now(),
                'expires_at' => now()->addMinutes($minutes),
            ]);
            $token = $this->issueDevice($session, 'Guest');
            $locked->occupancy = 'occupied';
            $locked->save();
            $this->audit->log((int) $locked->restaurant_id, $userId, 'table.session.opened', 'table_session', (int) $session->id);

            return ['session' => $session, 'token' => $token, 'pin' => $pin];
        }, 3);
    }

    public function renewAccess(DiningTable $table, int $userId): string
    {
        return DB::transaction(function () use ($table, $userId) {
            $session = TableSession::withoutGlobalScopes()->where('dining_table_id', $table->id)
                ->where('status', 'open')->lockForUpdate()->firstOrFail();
            do {
                $pin = (string) random_int(1000, 9999);
            } while ($session->pin_hash && Hash::check($pin, $session->pin_hash));
            $minutes = max(15, (int) $this->settings->get('session_minutes', (int) $table->restaurant_id, (int) $table->branch_id));
            $session->update([
                'pin_hash' => Hash::make($pin), 'pin_attempts' => 0, 'pin_locked_until' => null,
                'expires_at' => now()->addMinutes($minutes),
            ]);
            $this->audit->log((int) $table->restaurant_id, $userId, 'table.session.renewed', 'table_session', (int) $session->id);

            return $pin;
        }, 3);
    }

    /** @return array{session: TableSession, token: string} */
    public function join(DiningTable $table, string $pin): array
    {
        $result = DB::transaction(function () use ($table, $pin) {
            $session = $this->lockOpen($table);
            try {
                $this->assertPin($session, $pin);
            } catch (DomainException $exception) {
                return $exception;
            }

            return ['session' => $session, 'token' => $this->issueDevice($session, 'Guest')];
        });
        if ($result instanceof DomainException) {
            throw $result;
        }

        return $result;
    }

    /** @return array{request_id: int, poll_secret: string} */
    public function requestJoin(DiningTable $table): array
    {
        $secret = Str::random(40);
        $request = JoinRequest::withoutGlobalScopes()->create([
            'restaurant_id' => $table->restaurant_id,
            'dining_table_id' => $table->id,
            'secret_hash' => hash('sha256', $secret),
            'status' => 'pending',
            'expires_at' => now()->addMinutes(20),
        ]);

        return ['request_id' => (int) $request->id, 'poll_secret' => $secret];
    }

    /** @return array{status: string, token?: string, pin?: string} */
    public function pollJoin(int $requestId, string $secret): array
    {
        $request = JoinRequest::withoutGlobalScopes()->find($requestId);
        if (! $request || ! hash_equals($request->secret_hash, hash('sha256', $secret))) {
            throw new DomainException('Join request was not found.', 404);
        }
        if ($request->expires_at->isPast() && $request->status === 'pending') {
            $request->status = 'denied';
            $request->save();
        }
        if ($request->status !== 'approved' || ! $request->issued_token) {
            return ['status' => $request->status];
        }
        $token = Crypt::decryptString($request->issued_token);
        $request->issued_token = null;
        $request->save();

        return ['status' => 'approved', 'token' => $token];
    }

    /** @return array{session: TableSession, token: string, pin: string} */
    public function approveJoin(JoinRequest $request, ?int $userId): array
    {
        return DB::transaction(function () use ($request, $userId) {
            $table = DiningTable::withoutGlobalScopes()->findOrFail($request->dining_table_id);
            $open = TableSession::withoutGlobalScopes()
                ->where('dining_table_id', $table->id)
                ->where('status', 'open')
                ->first();
            if ($open) {
                $pin = (string) random_int(1000, 9999);
                $open->pin_hash = Hash::make($pin);
                $open->pin_attempts = 0;
                $open->pin_locked_until = null;
                $open->save();
                $token = $this->issueDevice($open, 'Approved guest');
                $session = $open;
            } else {
                $opened = $this->open($table, $userId, 1, true);
                $session = $opened['session'];
                $token = $opened['token'];
                $pin = $opened['pin'];
            }
            $request->status = 'approved';
            $request->issued_token = Crypt::encryptString($token);
            $request->save();

            return ['session' => $session, 'token' => $token, 'pin' => $pin];
        });
    }

    /** @return array{device: SessionDevice, session: TableSession, table: DiningTable} */
    public function authenticate(string $token): array
    {
        $device = SessionDevice::query()->where('token_hash', hash('sha256', $token))->whereNull('revoked_at')->first();
        if (! $device) {
            throw new DomainException('Table session is not valid.', 401);
        }
        $session = TableSession::withoutGlobalScopes()->find($device->table_session_id);
        if (! $session || $session->status !== 'open') {
            throw new DomainException('This table session is closed.', 401);
        }
        if ($session->expires_at && $session->expires_at->isPast()) {
            throw new DomainException('This table session has expired.', 401);
        }
        $table = DiningTable::withoutGlobalScopes()->findOrFail($session->dining_table_id);
        if ($table->qr_revoked || ! $this->isTableActive($table)) {
            throw new DomainException('Table ordering is unavailable.', 403);
        }
        $device->last_seen_at = now();
        $device->save();

        return ['device' => $device, 'session' => $session, 'table' => $table];
    }

    public function isTableActive(DiningTable $table): bool
    {
        return Branch::query()->whereKey($table->branch_id)->where('restaurant_id', $table->restaurant_id)
            ->where('is_active', true)->exists()
            && Restaurant::query()->whereKey($table->restaurant_id)->where('status', 'active')->exists();
    }

    public function transfer(TableSession $session, DiningTable $source, DiningTable $destination, int $userId, string $requestId): void
    {
        DB::transaction(function () use ($session, $source, $destination, $userId, $requestId) {
            $locked = TableSession::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            $prior = AuditLog::query()->where('restaurant_id', $locked->restaurant_id)
                ->where('subject_type', 'table_session')->where('subject_id', $locked->id)
                ->where('action', 'table.session.transferred')->where('context->request_id', $requestId)->first();
            if ($prior) {
                if ((int) $prior->context['from_table_id'] !== $source->id || (int) $prior->context['to_table_id'] !== $destination->id) {
                    throw new DomainException('This transfer was already submitted with different tables.', 409);
                }

                return;
            }
            if ($locked->status !== 'open' || $locked->expires_at?->isPast()) {
                throw new DomainException('Only a current table session can be moved.', 409);
            }
            if ((int) $locked->dining_table_id !== $source->id) {
                throw new DomainException('This party has already moved. Refresh the tables.', 409);
            }
            $orders = Order::query()->where('table_session_id', $locked->id)->orderBy('id')->lockForUpdate()->pluck('id');
            $tables = DiningTable::query()->whereIn('id', [$source->id, $destination->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $from = $tables->get($source->id);
            $to = $tables->get($destination->id);
            if (! $from || ! $to || (int) $to->branch_id !== (int) $locked->branch_id
                || (int) $from->branch_id !== (int) $locked->branch_id) {
                throw new DomainException('Choose a table in this branch.', 404);
            }
            $seatHeld = Reservation::query()->where('dining_table_id', $to->id)->where('status', 'booked')
                ->where('starts_at', '<=', now()->addMinutes(15))->where('ends_at', '>', now())->exists();
            $occupied = TableSession::query()->where('dining_table_id', $to->id)->where('status', 'open')->exists();
            if ($to->occupancy !== 'available' || $to->qr_revoked || $occupied || $seatHeld || $to->capacity < $locked->guest_count) {
                throw new DomainException('Choose an available table with an active QR and enough seats.');
            }

            $locked->update(['dining_table_id' => $to->id]);
            Order::query()->whereIn('id', $orders)->update(['dining_table_id' => $to->id]);
            ServiceRequest::query()->where('table_session_id', $locked->id)
                ->whereIn('status', ['open', 'accepted'])->update(['dining_table_id' => $to->id]);
            $from->update(['occupancy' => 'cleaning', 'order_state' => 'none', 'payment_state' => 'none']);
            $this->tables->sync((int) $to->id);
            $this->audit->log((int) $locked->restaurant_id, $userId, 'table.session.transferred', 'table_session', (int) $locked->id,
                ['from_table_id' => $from->id, 'to_table_id' => $to->id, 'request_id' => $requestId]);
        }, 3);
    }

    public function close(TableSession $session, ?int $userId, bool $force = false, ?int $expectedTable = null): void
    {
        DB::transaction(function () use ($session, $userId, $force, $expectedTable) {
            $locked = TableSession::withoutGlobalScopes()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== 'open') {
                throw new DomainException('Session is already closed.');
            }
            if ($expectedTable !== null && (int) $locked->dining_table_id !== $expectedTable) {
                throw new DomainException('This party has already moved. Refresh the tables.', 409);
            }
            $orderIds = Order::withoutGlobalScopes()->where('table_session_id', $locked->id)->pluck('id');
            $due = Invoice::withoutGlobalScopes()
                ->whereIn('order_id', $orderIds)
                ->where('status', '!=', 'void')
                ->get()
                ->sum(fn (Invoice $invoice) => (int) $invoice->total_minor - (int) $invoice->paid_minor);
            $unbilled = Order::withoutGlobalScopes()
                ->where('table_session_id', $locked->id)
                ->whereNotIn('status', ['cancelled', 'held', 'completed'])
                ->whereDoesntHave('invoices', fn ($query) => $query->where('status', '!=', 'void'))
                ->exists();
            if (! $force && ($due > 0 || $unbilled)) {
                throw new DomainException('Settle the bill before closing this table.');
            }
            $locked->status = 'closed';
            $locked->closed_at = now();
            $locked->save();
            SessionDevice::query()->where('table_session_id', $locked->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $table = DiningTable::withoutGlobalScopes()->findOrFail($locked->dining_table_id);
            $table->occupancy = 'cleaning';
            $table->order_state = 'none';
            $table->payment_state = 'none';
            $table->save();
            $this->audit->log((int) $locked->restaurant_id, $userId, 'table.session.closed', 'table_session', (int) $locked->id);
        });
    }

    public function markAvailable(DiningTable $table): void
    {
        DB::transaction(function () use ($table): void {
            $locked = DiningTable::withoutGlobalScopes()->whereKey($table->id)->lockForUpdate()->firstOrFail();
            if ($locked->occupancy !== 'cleaning'
                || TableSession::withoutGlobalScopes()->where('dining_table_id', $locked->id)->where('status', 'open')->exists()) {
                throw new DomainException('Only a table being cleaned without an open session can be made available.');
            }
            $locked->occupancy = 'available';
            $locked->order_state = 'none';
            $locked->payment_state = 'none';
            $locked->save();
        });
    }

    private function lockOpen(DiningTable $table): TableSession
    {
        $session = TableSession::withoutGlobalScopes()
            ->where('dining_table_id', $table->id)
            ->where('status', 'open')
            ->lockForUpdate()
            ->first();
        if (! $session) {
            throw new DomainException('There is no open session at this table.', 404);
        }
        if ($session->expires_at && $session->expires_at->isPast()) {
            throw new DomainException('This table session has expired.', 401);
        }

        return $session;
    }

    private function assertPin(TableSession $session, string $pin): void
    {
        if ($session->pin_locked_until && $session->pin_locked_until->isFuture()) {
            throw new DomainException('Too many PIN attempts. Ask staff for help.', 429);
        }
        if (! $session->pin_hash || ! Hash::check($pin, $session->pin_hash)) {
            $session->pin_attempts++;
            if ($session->pin_attempts >= 5) {
                $session->pin_attempts = 0;
                $session->pin_locked_until = now()->addMinutes(10);
            }
            $session->save();
            throw new DomainException('Incorrect table PIN.');
        }
        $session->pin_attempts = 0;
        $session->pin_locked_until = null;
        $session->save();
    }

    private function issueDevice(TableSession $session, string $label): string
    {
        $token = Str::random(48);
        SessionDevice::query()->create([
            'table_session_id' => $session->id,
            'token_hash' => hash('sha256', $token),
            'label' => $label,
            'last_seen_at' => now(),
        ]);

        return $token;
    }
}
