import { mkdirSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'

const root = join(import.meta.dirname, '..', '..', 'apps', 'backend', 'app', 'Models')
mkdirSync(root, { recursive: true })

const soft = new Set(['Customer', 'Product', 'Restaurant'])
const table = {
  FeedbackEntry: 'feedback',
  PrinterDevice: 'printers',
}
const casts = {
  Product: `['allergens' => 'array', 'is_active' => 'boolean', 'is_featured' => 'boolean', 'is_new' => 'boolean', 'sold_out' => 'boolean', 'is_combo' => 'boolean']`,
  Promotion: `['product_ids' => 'array', 'category_ids' => 'array', 'branch_ids' => 'array', 'auto_apply' => 'boolean', 'stackable' => 'boolean', 'is_active' => 'boolean', 'starts_at' => 'datetime', 'ends_at' => 'datetime']`,
  Restaurant: `['languages' => 'array', 'onboarding' => 'array', 'branding' => 'array', 'is_demo' => 'boolean', 'trial_ends_at' => 'datetime', 'subscription_ends_at' => 'datetime', 'grace_ends_at' => 'datetime']`,
  Branch: `['hours' => 'array', 'is_active' => 'boolean', 'accepts_remote_orders' => 'boolean']`,
  Order: `['prices_include_tax' => 'boolean', 'scheduled_for' => 'datetime']`,
  Invoice: `['prices_include_tax' => 'boolean', 'snapshot' => 'array', 'finalized_at' => 'datetime', 'voided_at' => 'datetime']`,
  Setting: `['value' => 'array', 'is_secret' => 'boolean']`,
  FeatureFlag: `['payload' => 'array', 'enabled' => 'boolean']`,
  OutboxEvent: `['payload' => 'array']`,
  IdempotencyRecord: `['response' => 'array']`,
  ActivityNotification: `['data' => 'array', 'read_at' => 'datetime', 'acknowledged_at' => 'datetime']`,
  AuditLog: `['context' => 'array']`,
  DeliveryZone: `['areas' => 'array', 'is_active' => 'boolean']`,
  GiftCard: `['is_active' => 'boolean', 'expires_at' => 'datetime']`,
  MenuCategory: `['is_active' => 'boolean']`,
  DiningTable: `['qr_revoked' => 'boolean']`,
  TableSession: `['opened_at' => 'datetime', 'expires_at' => 'datetime', 'closed_at' => 'datetime', 'pin_locked_until' => 'datetime']`,
  ServiceRequest: `['accepted_at' => 'datetime', 'completed_at' => 'datetime', 'escalated_at' => 'datetime']`,
  Reservation: `['starts_at' => 'datetime', 'ends_at' => 'datetime']`,
  Expense: `['spent_on' => 'date', 'recurring' => 'boolean', 'approved_at' => 'datetime']`,
  Payment: `['verified_at' => 'datetime']`,
  Refund: `['food_prepared' => 'boolean', 'restore_stock' => 'boolean']`,
  CashSession: `['opened_at' => 'datetime', 'closed_at' => 'datetime']`,
  Customer: `['birthday' => 'date']`,
  Announcement: `['is_active' => 'boolean', 'starts_at' => 'datetime', 'ends_at' => 'datetime']`,
  SubscriptionPlan: `['modules' => 'array', 'is_active' => 'boolean']`,
  WaitingEntry: `['seated_at' => 'datetime']`,
  OrderItem: `['deducted_at' => 'datetime']`,
  FeedbackEntry: `['anonymous' => 'boolean']`,
  PrinterDevice: `['is_active' => 'boolean']`,
  User: '',
}

const models = [
  ['SubscriptionPlan', 'Model'],
  ['Restaurant', 'Model'],
  ['Branch', 'RestaurantModel'],
  ['Role', 'Model'],
  ['Permission', 'Model'],
  ['Floor', 'RestaurantModel'],
  ['KitchenStation', 'RestaurantModel'],
  ['DiningTable', 'RestaurantModel'],
  ['TableSession', 'RestaurantModel'],
  ['SessionDevice', 'Model'],
  ['JoinRequest', 'RestaurantModel'],
  ['Unit', 'Model'],
  ['Ingredient', 'RestaurantModel'],
  ['MenuCategory', 'RestaurantModel'],
  ['Product', 'RestaurantModel'],
  ['ProductTranslation', 'Model'],
  ['ProductBranchPrice', 'Model'],
  ['ProductVariation', 'Model'],
  ['ModifierGroup', 'RestaurantModel'],
  ['Modifier', 'Model'],
  ['Recipe', 'RestaurantModel'],
  ['RecipeItem', 'Model'],
  ['InventoryLocation', 'RestaurantModel'],
  ['InventoryBalance', 'RestaurantModel'],
  ['StockBatch', 'RestaurantModel'],
  ['InventoryMovement', 'RestaurantModel'],
  ['Supplier', 'RestaurantModel'],
  ['PurchaseOrder', 'RestaurantModel'],
  ['PurchaseOrderItem', 'Model'],
  ['GoodsReceipt', 'RestaurantModel'],
  ['GoodsReceiptItem', 'Model'],
  ['SupplierPayment', 'RestaurantModel'],
  ['ExpenseCategory', 'RestaurantModel'],
  ['Expense', 'RestaurantModel'],
  ['Customer', 'RestaurantModel'],
  ['CustomerAddress', 'Model'],
  ['CustomerConsent', 'Model'],
  ['LoyaltyAccount', 'RestaurantModel'],
  ['LoyaltyTransaction', 'RestaurantModel'],
  ['Promotion', 'RestaurantModel'],
  ['GiftCard', 'RestaurantModel'],
  ['DeliveryZone', 'RestaurantModel'],
  ['NumberSequence', 'Model'],
  ['Order', 'RestaurantModel'],
  ['OrderItem', 'RestaurantModel'],
  ['OrderItemModifier', 'Model'],
  ['OrderStatusHistory', 'Model'],
  ['KitchenTicket', 'RestaurantModel'],
  ['KitchenTicketItem', 'Model'],
  ['Invoice', 'RestaurantModel'],
  ['InvoiceLine', 'Model'],
  ['Payment', 'RestaurantModel'],
  ['Refund', 'RestaurantModel'],
  ['LedgerEntry', 'RestaurantModel'],
  ['CashRegister', 'RestaurantModel'],
  ['CashSession', 'RestaurantModel'],
  ['CashMovement', 'Model'],
  ['WaitingEntry', 'RestaurantModel'],
  ['Reservation', 'RestaurantModel'],
  ['ServiceRequest', 'RestaurantModel'],
  ['FeedbackEntry', 'RestaurantModel'],
  ['ActivityNotification', 'RestaurantModel'],
  ['PrinterDevice', 'RestaurantModel'],
  ['PrintJob', 'RestaurantModel'],
  ['AuditLog', 'RestaurantModel'],
  ['AiRequestLog', 'RestaurantModel'],
  ['OutboxEvent', 'RestaurantModel'],
  ['IdempotencyRecord', 'RestaurantModel'],
  ['Setting', 'Model'],
  ['FeatureFlag', 'Model'],
  ['Announcement', 'Model'],
  ['SupportTicket', 'Model'],
  ['TicketMessage', 'Model'],
  ['BackupRecord', 'Model'],
  ['WorkShift', 'RestaurantModel'],
  ['AttendanceRecord', 'RestaurantModel'],
  ['SyncCursor', 'RestaurantModel'],
  ['QrScan', 'Model'],
  ['License', 'RestaurantModel'],
  ['RestaurantSubscription', 'RestaurantModel'],
  ['SubscriptionPayment', 'RestaurantModel'],
]

const relations = {
  Restaurant: `
    public function branches(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(Branch::class); }
    public function users(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(User::class); }
`,
  Branch: `
    public function restaurant(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsTo { return $this->belongsTo(Restaurant::class); }
    public function floors(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(Floor::class); }
    public function tables(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(DiningTable::class); }
`,
  Role: `
    public function permissions(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsToMany { return $this->belongsToMany(Permission::class); }
`,
  DiningTable: `
    public function floor(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsTo { return $this->belongsTo(Floor::class); }
    public function sessions(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(TableSession::class); }
    public function waiter(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsTo { return $this->belongsTo(User::class, 'assigned_waiter_id'); }
`,
  TableSession: `
    public function table(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsTo { return $this->belongsTo(DiningTable::class, 'dining_table_id'); }
    public function devices(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(SessionDevice::class); }
    public function orders(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(Order::class); }
`,
  Product: `
    public function category(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsTo { return $this->belongsTo(MenuCategory::class, 'category_id'); }
    public function station(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsTo { return $this->belongsTo(KitchenStation::class, 'station_id'); }
    public function translations(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(ProductTranslation::class); }
    public function variations(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(ProductVariation::class); }
    public function modifierGroups(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsToMany { return $this->belongsToMany(ModifierGroup::class); }
    public function recipes(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(Recipe::class); }
`,
  ModifierGroup: `
    public function modifiers(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(Modifier::class); }
`,
  Recipe: `
    public function items(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(RecipeItem::class); }
`,
  Order: `
    public function items(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(OrderItem::class); }
    public function invoices(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(Invoice::class); }
    public function table(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsTo { return $this->belongsTo(DiningTable::class, 'dining_table_id'); }
    public function session(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsTo { return $this->belongsTo(TableSession::class, 'table_session_id'); }
    public function history(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(OrderStatusHistory::class); }
`,
  OrderItem: `
    public function modifiers(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(OrderItemModifier::class); }
    public function product(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsTo { return $this->belongsTo(Product::class); }
    public function order(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsTo { return $this->belongsTo(Order::class); }
`,
  Invoice: `
    public function lines(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(InvoiceLine::class); }
    public function payments(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(Payment::class); }
    public function order(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsTo { return $this->belongsTo(Order::class); }
`,
  MenuCategory: `
    public function products(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(Product::class, 'category_id'); }
    public function children(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(MenuCategory::class, 'parent_id'); }
`,
  Ingredient: `
    public function unit(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsTo { return $this->belongsTo(Unit::class); }
`,
  KitchenTicket: `
    public function items(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(KitchenTicketItem::class); }
    public function station(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsTo { return $this->belongsTo(KitchenStation::class, 'station_id'); }
    public function order(): \\Illuminate\\Database\\Eloquent\\Relations\\BelongsTo { return $this->belongsTo(Order::class); }
`,
  Customer: `
    public function loyalty(): \\Illuminate\\Database\\Eloquent\\Relations\\HasOne { return $this->hasOne(LoyaltyAccount::class); }
    public function addresses(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(CustomerAddress::class); }
`,
  CashSession: `
    public function movements(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(CashMovement::class); }
`,
  SupportTicket: `
    public function messages(): \\Illuminate\\Database\\Eloquent\\Relations\\HasMany { return $this->hasMany(TicketMessage::class); }
`,
}

for (const [name, base] of models) {
  const uses = []
  if (soft.has(name)) uses.push('use Illuminate\\Database\\Eloquent\\SoftDeletes;')
  const traits = soft.has(name) ? '\n    use SoftDeletes;\n' : ''
  const tableLine = table[name] ? `\n    protected $table = '${table[name]}';\n` : ''
  const castLine = casts[name] ? `\n    protected $casts = ${casts[name]};\n` : ''
  const rel = relations[name] ?? ''
  const php = `<?php

declare(strict_types=1);

namespace App\\Models;

${uses.join('\n')}
class ${name} extends ${base}
{${traits}${tableLine}${castLine}${rel}}
`
  writeFileSync(join(root, `${name}.php`), php.replace('\n\nclass', '\nclass'))
}

console.log(`wrote ${models.length} models`)
