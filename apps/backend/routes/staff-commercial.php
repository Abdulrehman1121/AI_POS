<?php

use App\Models\Customer;
use App\Models\CustomerConsent;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\IdempotencyRecord;
use App\Models\LoyaltyAccount;
use App\Models\LoyaltyTransaction;
use App\Models\Order;
use App\Models\Promotion;
use App\Models\Restaurant;
use App\Models\User;
use App\Services\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

$remember = function (User $actor, string $type, array $input, Closure $write) {
    return DB::transaction(function () use ($actor, $type, $input, $write) {
        $signature = hash('sha256', json_encode([$type, $actor->branch_id, $actor->id, $input], JSON_THROW_ON_ERROR));
        $receipt = IdempotencyRecord::query()->firstOrCreate(
            ['restaurant_id' => $actor->restaurant_id, 'key' => $input['idempotency_key']],
            ['resource_type' => $type, 'request_hash' => $signature],
        );
        abort_if($receipt->request_hash !== $signature || $receipt->resource_type !== $type,
            409, 'This idempotency key was used for a different transaction.');
        if ($receipt->response === null) {
            $receipt->update(['response' => $write()]);
        }

        return $receipt->response;
    }, 3);
};

$customers = fn (User $actor) => Customer::query()->where('restaurant_id', $actor->restaurant_id);
Route::get('/staff/customers', function (Request $request) use ($staff, $customers) {
    $actor = $staff($request, 'customers.manage');
    $records = $customers($actor)->with('loyalty:id,customer_id,points_balance,tier')->latest('id')->limit(100)->get();
    $consents = CustomerConsent::query()->whereIn('customer_id', $records->pluck('id'))->where('purpose', 'marketing')
        ->whereIn('id', CustomerConsent::query()->selectRaw('MAX(id)')->where('purpose', 'marketing')->groupBy('customer_id'))
        ->get()->keyBy('customer_id');

    return $records->map(fn (Customer $customer) => $customer->only(['id', 'name', 'phone', 'email', 'segment'])
        + ['points' => (int) ($customer->loyalty?->points_balance ?? 0), 'marketing_consent' => $consents->has($customer->id) ? (bool) $consents[$customer->id]->granted : null]);
});
Route::post('/staff/customers', function (Request $request, AuditLogger $audit) use ($staff, $remember) {
    $actor = $staff($request, 'customers.manage');
    $input = $request->validate([
        'name' => 'required|string|max:120', 'phone' => 'nullable|string|max:32', 'email' => 'nullable|email|max:255',
        'idempotency_key' => 'required|uuid',
    ]);

    return $remember($actor, 'customer', $input, function () use ($actor, $input, $audit) {
        $customer = Customer::query()->create([
            'restaurant_id' => $actor->restaurant_id, 'public_id' => Str::uuid(), 'name' => $input['name'],
            'phone' => $input['phone'] ?? null, 'email' => $input['email'] ?? null,
        ]);
        $audit->log((int) $actor->restaurant_id, $actor->id, 'customer.created', 'customer', (int) $customer->id);

        return ['id' => $customer->id];
    });
});
Route::post('/staff/pos/customer-lookup', function (Request $request) use ($staff, $customers) {
    $actor = $staff($request, 'orders.create');
    $input = $request->validate(['contact' => 'required|string|min:5|max:255']);
    $contact = trim($input['contact']);
    $matches = $customers($actor)
        ->where(fn ($query) => $query->where('phone', $contact)->orWhereRaw('LOWER(email) = ?', [Str::lower($contact)]))
        ->limit(2)->get(['public_id', 'name']);
    abort_if($matches->isEmpty(), 404, 'No customer matches that phone or email.');
    abort_if($matches->count() > 1, 409, 'More than one customer uses this contact. Try their other contact.');

    return $matches->first();
})->middleware('throttle:30,1,pos-customer-lookup:');

Route::get('/staff/customers/{id}/history', function (Request $request, int $id) use ($staff, $customers, $scope, $businessDay) {
    $actor = $staff($request, 'customers.manage');
    $customer = $customers($actor)->findOrFail($id);
    $account = LoyaltyAccount::query()->where('restaurant_id', $actor->restaurant_id)
        ->where('customer_id', $customer->id)->first();

    return [
        'timezone' => $businessDay($actor)->getTimezone()->getName(),
        'orders' => $scope(Order::class, $actor)->where('customer_id', $customer->id)->latest('id')->limit(20)
            ->get(['id', 'number', 'status', 'channel', 'total_minor', 'created_at']),
        'loyalty' => $account ? LoyaltyTransaction::query()->where('restaurant_id', $actor->restaurant_id)
            ->where('loyalty_account_id', $account->id)->latest('id')->limit(20)->get(['id', 'points', 'reason', 'created_at']) : [],
    ];
});
Route::get('/staff/customers/{id}/export', function (Request $request, int $id, AuditLogger $audit) use ($staff, $customers) {
    $actor = $staff($request, 'customers.manage');
    $staff($request, 'backups.manage');
    $customer = $customers($actor)->findOrFail($id);
    $account = LoyaltyAccount::query()->where('restaurant_id', $actor->restaurant_id)
        ->where('customer_id', $customer->id)->first();
    $currency = Restaurant::query()->findOrFail($actor->restaurant_id)->currency;
    $addressFields = ['label', 'line', 'area', 'postal_code', 'created_at'];
    $consentFields = ['purpose', 'granted', 'recorded_at', 'source'];
    $orderFields = ['public_id', 'number', 'channel', 'status', 'subtotal_minor', 'discount_minor', 'service_minor', 'tax_minor',
        'delivery_fee_minor', 'total_minor', 'created_at'];
    $loyaltyFields = ['points', 'reason', 'created_at'];
    $audit->log((int) $actor->restaurant_id, $actor->id, 'customer.export_requested', 'customer', $customer->id);

    return response()->streamJson([
        'schema_version' => 1,
        'exported_at' => now()->toIso8601String(),
        'currency' => $currency,
        'customer' => $customer->only(['public_id', 'name', 'phone', 'email', 'segment', 'created_at'])
            + ['birthday' => $customer->birthday?->toDateString()],
        'addresses' => $customer->addresses()->select(['id', ...$addressFields])->lazyById(250)
            ->map(fn ($address) => $address->only($addressFields)),
        'consent' => CustomerConsent::query()->where('customer_id', $customer->id)->select(['id', ...$consentFields])->lazyById(250)
            ->map(fn ($consent) => array_replace($consent->only($consentFields), ['granted' => (bool) $consent->granted])),
        'loyalty_account' => $account?->only(['points_balance', 'tier']),
        'loyalty_transactions' => $account ? LoyaltyTransaction::query()->where('restaurant_id', $actor->restaurant_id)
            ->where('loyalty_account_id', $account->id)->select(['id', ...$loyaltyFields])->lazyById(250)
            ->map(fn ($entry) => $entry->only($loyaltyFields)) : [],
        'orders' => Order::query()->where('restaurant_id', $actor->restaurant_id)->where('customer_id', $customer->id)
            ->select(['id', ...$orderFields])->lazyById(250)->map(fn ($order) => $order->only($orderFields)),
    ], headers: [
        'Content-Disposition' => 'attachment; filename="customer-'.$customer->id.'.json"',
        'Cache-Control' => 'private, no-store',
    ]);
})->middleware('throttle:12,1,customer-export:');
Route::post('/staff/customers/{id}/consent', function (Request $request, int $id, AuditLogger $audit) use ($staff, $customers) {
    $actor = $staff($request, 'customers.manage');
    $data = $request->validate(['granted' => 'required|boolean']);
    DB::transaction(function () use ($customers, $actor, $id, $data, $audit) {
        $customer = $customers($actor)->lockForUpdate()->findOrFail($id);
        $latest = CustomerConsent::query()->where('customer_id', $customer->id)->where('purpose', 'marketing')->latest('id')->first();
        if ($latest && (bool) $latest->granted === (bool) $data['granted']) {
            return;
        }
        CustomerConsent::query()->create([
            'customer_id' => $customer->id, 'purpose' => 'marketing',
            'granted' => $data['granted'], 'recorded_at' => now(), 'source' => 'staff',
        ]);
        $audit->log((int) $actor->restaurant_id, $actor->id, 'customer.consent_updated', 'customer', (int) $customer->id);
    }, 3);

    return response()->noContent();
});
Route::post('/staff/customers/{id}/loyalty', function (Request $request, int $id, AuditLogger $audit) use ($staff, $remember, $customers) {
    $actor = $staff($request, 'customers.manage');
    $input = $request->validate([
        'points' => 'required|integer|min:-100000|max:100000|not_in:0',
        'reason' => 'required|string|max:255',
        'idempotency_key' => 'required|uuid',
    ]);
    $customer = $customers($actor)->findOrFail($id);

    return $remember($actor, 'loyalty', $input + ['customer_id' => $customer->id], function () use ($actor, $customer, $input, $audit) {
        Customer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
        $identity = ['restaurant_id' => $actor->restaurant_id, 'customer_id' => $customer->id];
        $account = LoyaltyAccount::query()->where($identity)->lockForUpdate()->first() ?? LoyaltyAccount::query()->create($identity);
        $balance = (int) $account->points_balance + (int) $input['points'];
        abort_if($input['points'] < 0 && $balance < 0, 422, 'That adjustment exceeds the available points.');
        $entry = LoyaltyTransaction::query()->create([
            'restaurant_id' => $actor->restaurant_id, 'loyalty_account_id' => $account->id,
            'points' => $input['points'], 'reason' => $input['points'] > 0 ? 'manual_credit' : 'manual_debit', 'note' => $input['reason'],
        ]);
        $account->update(['points_balance' => $balance]);
        $audit->log((int) $actor->restaurant_id, $actor->id, 'loyalty.adjusted', 'loyalty_transaction', (int) $entry->id);

        return ['id' => $entry->id, 'points' => $balance];
    });
});

Route::get('/staff/expenses', function (Request $request) use ($staff, $scope) {
    $actor = $staff($request, $request->user()->hasPermission('expenses.manage') ? 'expenses.manage' : 'expenses.approve');

    return $scope(Expense::class, $actor)->latest('id')->limit(100)->get();
});
Route::post('/staff/expenses', function (Request $request, AuditLogger $audit) use ($staff, $remember) {
    $actor = $staff($request, 'expenses.manage');
    $input = $request->validate([
        'category' => 'required|string|max:100', 'description' => 'required|string|max:255',
        'amount_minor' => 'required|integer|min:1|max:99999999', 'spent_on' => 'required|date_format:Y-m-d',
        'idempotency_key' => 'required|uuid',
    ]);
    $slug = Str::slug($input['category']) ?: 'category-'.substr(hash('sha256', $input['category']), 0, 12);

    return $remember($actor, 'expense', $input, function () use ($actor, $input, $slug, $audit) {
        $category = ExpenseCategory::query()->firstOrCreate(['restaurant_id' => $actor->restaurant_id, 'slug' => $slug],
            ['name' => $input['category']]);
        $expense = Expense::query()->create([
            'restaurant_id' => $actor->restaurant_id, 'branch_id' => $actor->branch_id, 'category_id' => $category->id,
            'description' => $input['description'], 'amount_minor' => $input['amount_minor'], 'spent_on' => $input['spent_on'],
            'status' => 'draft', 'submitted_by' => $actor->id,
        ]);
        $audit->log((int) $actor->restaurant_id, $actor->id, 'expense.drafted', 'expense', (int) $expense->id);

        return ['id' => $expense->id];
    });
});
Route::post('/staff/expenses/{id}/decision', function (Request $request, int $id, AuditLogger $audit) use ($staff, $scope) {
    $actor = $staff($request, 'expenses.approve');
    $data = $request->validate(['status' => 'required|in:approved,rejected']);
    DB::transaction(function () use ($actor, $id, $data, $audit, $scope) {
        $expense = $scope(Expense::class, $actor)->lockForUpdate()->findOrFail($id);
        if ($expense->status === $data['status']) {
            return;
        }
        abort_if($expense->status !== 'draft', 409, 'This expense already has a decision.');
        $expense->update([
            'status' => $data['status'], 'approved_by' => $data['status'] === 'approved' ? $actor->id : null,
            'approved_at' => $data['status'] === 'approved' ? now() : null,
        ]);
        $audit->log((int) $actor->restaurant_id, $actor->id, 'expense.'.$data['status'], 'expense', $id);
    }, 3);

    return response()->noContent();
});

$branchPromotions = fn (User $actor) => Promotion::query()->where('restaurant_id', $actor->restaurant_id)
    ->whereJsonContains('branch_ids', (int) $actor->branch_id);
Route::get('/staff/promotions', function (Request $request) use ($staff, $branchPromotions) {
    return $branchPromotions($staff($request, 'promotions.manage'))->latest('id')->limit(100)->get();
});
Route::post('/staff/promotions', function (Request $request) use ($staff) {
    $actor = $staff($request, 'promotions.manage');
    $data = $request->validate([
        'name' => 'required|string|max:120', 'code' => 'required|alpha_dash:ascii|max:32',
        'percent' => 'required|integer|min:1|max:100', 'usage_limit' => 'nullable|integer|min:1|max:100000',
    ]);
    $code = Str::upper($data['code']);

    return DB::transaction(function () use ($actor, $code, $data) {
        Restaurant::query()->whereKey($actor->restaurant_id)->lockForUpdate()->firstOrFail();
        $existing = Promotion::query()->where('restaurant_id', $actor->restaurant_id)->where('code', $code)->first();
        if ($existing) {
            abort_unless($existing->branch_ids === [(int) $actor->branch_id] && $existing->name === $data['name']
                && $existing->type === 'percent' && (int) $existing->value === (int) $data['percent'] * 100
                && (int) $existing->usage_limit === (int) ($data['usage_limit'] ?? null), 409, 'This coupon code is already in use.');

            return $existing;
        }

        return Promotion::query()->create([
            'restaurant_id' => $actor->restaurant_id, 'branch_ids' => [(int) $actor->branch_id],
            'name' => $data['name'], 'code' => $code, 'type' => 'percent', 'value' => (int) $data['percent'] * 100,
            'usage_limit' => $data['usage_limit'] ?? null,
        ]);
    }, 3);
});
Route::post('/staff/promotions/{id}/availability', function (Request $request, int $id) use ($staff, $branchPromotions) {
    $actor = $staff($request, 'promotions.manage');
    $data = $request->validate(['active' => 'required|boolean']);
    $promotion = $branchPromotions($actor)->findOrFail($id);
    abort_unless($promotion->branch_ids === [(int) $actor->branch_id], 403);
    $promotion->update(['is_active' => $data['active']]);

    return response()->noContent();
});
