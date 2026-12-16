<?php
use App\Models\{User,DiningTable,Product,Order,TableSession,Invoice,Payment,ServiceRequest,CashRegister};
use App\Services\{OrderService,TableSessionService,BillingService,PricingService};
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Route,Hash,DB};

Route::post('/login', function(Request $r) {
    $v=$r->validate(['email'=>'required|email','password'=>'required|string|max:255']);
    $u=User::where('email',$v['email'])->first();
    abort_unless($u && $u->is_active && !$u->two_factor_confirmed_at && Hash::check($v['password'],$u->password),401,'Invalid credentials or unsupported authentication mode.');
    abort_unless($u->restaurant_id && $u->branch_id,403,'Branch assignment required.');
    return ['token'=>$u->createToken('terminal',['*'],now()->addHours(8))->plainTextToken,'user'=>$u,'permissions'=>$u->permissionSlugs()];
})->middleware('throttle:5,1');

$table = fn($qr)=>DiningTable::where('public_id',$qr)->where('qr_revoked',false)->firstOrFail();
$menu = fn($rid)=>Product::where('restaurant_id',$rid)->where('is_active',true)->where('sold_out',false)->with('category','translations')->get(['id','restaurant_id','category_id','name','description','price_minor','serves','cuisine','spice_level','diet','allergens']);
Route::get('/menu/{qr}',fn($qr)=>['table'=>$table($qr)->only(['name','public_id']),'products'=>$menu($table($qr)->restaurant_id)])->middleware('throttle:60,1');
Route::post('/menu/{qr}/join',function(Request $r,$qr)use($table){$v=$r->validate(['pin'=>'required|digits:4']);$j=app(TableSessionService::class)->join($table($qr),$v['pin']);return ['token'=>$j['token']];})->middleware('throttle:5,1');
$guest=fn(Request $r)=>app(TableSessionService::class)->authenticate((string)$r->bearerToken());
$lines=['lines'=>'required|array|min:1|max:40','lines.*'=>'array:product_id,qty,note','lines.*.product_id'=>'required|integer|min:1','lines.*.qty'=>'required|integer|min:1|max:50','lines.*.note'=>'nullable|string|max:500','idempotency_key'=>'required|uuid'];
Route::post('/guest/orders',function(Request $r)use($guest,$lines){$g=$guest($r);$s=$g['session'];$v=$r->validate($lines);return app(OrderService::class)->place($v+['restaurant_id'=>$s->restaurant_id,'branch_id'=>$s->branch_id,'channel'=>'qr'],null,$s,$g['device']->id); })->middleware('throttle:30,1');
Route::get('/guest/orders',function(Request $r)use($guest){$s=$guest($r)['session'];return Order::where('table_session_id',$s->id)->with('items')->get();})->middleware('throttle:60,1');
Route::post('/guest/service',function(Request $r)use($guest){$s=$guest($r)['session'];$v=$r->validate(['type'=>'required|in:waiter,water,tissues,cutlery,bill,assistance']);return ServiceRequest::firstOrCreate($v+['restaurant_id'=>$s->restaurant_id,'branch_id'=>$s->branch_id,'dining_table_id'=>$s->dining_table_id,'table_session_id'=>$s->id,'status'=>'open']);})->middleware('throttle:10,1');
Route::middleware(['auth:sanctum','throttle:120,1'])->group(function()use($menu,$lines){
    $staff=function(Request $r,string $permission){$u=$r->user();abort_unless($u->is_active && $u->restaurant_id && $u->branch_id && $u->hasPermission($permission),403);abort_unless(DB::table('branches')->where('id',$u->branch_id)->where('restaurant_id',$u->restaurant_id)->where('is_active',true)->exists(),403);return $u;};
    $scope=fn($class,$u)=>$class::where('restaurant_id',$u->restaurant_id)->where('branch_id',$u->branch_id);
    Route::post('/logout',function(Request $r){$r->user()->currentAccessToken()->delete();return response()->noContent();});
    Route::get('/staff/menu',fn(Request $r)=>$menu($staff($r,'orders.create')->restaurant_id));
    Route::get('/staff/tables',function(Request $r)use($staff,$scope){return $scope(DiningTable::class,$staff($r,'tables.session'))->get();});
    Route::post('/staff/tables/{id}/open',function(Request $r,$id)use($staff,$scope){$u=$staff($r,'tables.session');$v=$r->validate(['guests'=>'required|integer|min:1|max:100']);$j=app(TableSessionService::class)->open($scope(DiningTable::class,$u)->findOrFail($id),$u->id,$v['guests'],true);return ['session_id'=>$j['session']->id,'pin'=>$j['pin']];});
    Route::get('/staff/orders',fn(Request $r)=>$scope(Order::class,$staff($r,'orders.view'))->with('items','invoices')->latest()->limit(100)->get());
    Route::post('/staff/orders',function(Request $r)use($staff,$lines){$u=$staff($r,'orders.create');return app(OrderService::class)->place($r->validate($lines)+['restaurant_id'=>$u->restaurant_id,'branch_id'=>$u->branch_id,'channel'=>'pos'],$u);});
    Route::post('/staff/orders/{id}/transition',function(Request $r,$id)use($staff,$scope){$v=$r->validate(['status'=>'required|in:accepted,preparing,ready,served,cancelled','item_ids'=>'sometimes|array','item_ids.*'=>'integer']);$u=$staff($r,match($v['status']){'served'=>'orders.serve','cancelled'=>'orders.cancel',default=>'kitchen.update'});return app(OrderService::class)->transition($scope(Order::class,$u)->findOrFail($id),$v['status'],$v['item_ids']??[],$u);});
    Route::post('/staff/orders/{id}/invoice',function(Request $r,$id)use($staff,$scope){$u=$staff($r,'payments.record');return app(BillingService::class)->openForOrder($scope(Order::class,$u)->findOrFail($id),$u);});
    Route::post('/staff/invoices/{id}/pay',function(Request $r,$id)use($staff,$scope){$u=$staff($r,'payments.record');$v=$r->validate(['method'=>'required|in:cash,card,raast,bank,wallet','amount_minor'=>'required|integer|min:1','tendered_minor'=>'required_if:method,cash|integer|min:1','reference'=>'nullable|string|max:64','idempotency_key'=>'required|uuid']);return app(BillingService::class)->pay($scope(Invoice::class,$u)->findOrFail($id),$v,$u);});
    Route::post('/staff/payments/{id}/verify',function(Request $r,$id)use($staff,$scope){$u=$staff($r,'payments.verify');return app(BillingService::class)->verify($scope(Payment::class,$u)->findOrFail($id),$u);});
    Route::get('/staff/service',fn(Request $r)=>$scope(ServiceRequest::class,$staff($r,'service.manage'))->where('status','open')->get());
    Route::post('/staff/service/{id}/complete',function(Request $r,$id)use($staff,$scope){$u=$staff($r,'service.manage');$n=$scope(ServiceRequest::class,$u)->where('id',$id)->where('status','open')->update(['status'=>'completed','completed_by'=>$u->id,'completed_at'=>now()]);abort_unless($n,409);return response()->noContent();});
});
