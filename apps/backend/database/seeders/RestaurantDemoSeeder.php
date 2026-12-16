<?php
namespace Database\Seeders;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\{DB,Hash};
use Illuminate\Support\Str;
use App\Support\PermissionCatalog;
use App\Models\{Role,Permission,User,Restaurant,Branch,Floor,DiningTable,Product,MenuCategory,KitchenStation};
class RestaurantDemoSeeder extends Seeder {
 public function run(): void {
  if (!app()->environment('local','testing') || !env('RESTAURANT_DEMO_PASSWORD')) throw new \RuntimeException('Demo seeding requires local/testing and RESTAURANT_DEMO_PASSWORD.');
  DB::transaction(function(){
   foreach(PermissionCatalog::permissions() as $p) Permission::updateOrCreate(['slug'=>$p['slug']],$p);
   foreach(PermissionCatalog::roles() as $slug=>$perms){$role=Role::updateOrCreate(['slug'=>$slug],['name'=>str_replace('_',' ',$slug),'is_system'=>true]);$role->permissions()->sync(Permission::whereIn('slug',$perms)->pluck('id'));}
   foreach(['Urban Spice','Wok & Flame','Brew District'] as $i=>$name){
    $r=Restaurant::firstOrCreate(['slug'=>Str::slug($name)],['public_id'=>Str::uuid(),'name'=>$name,'is_demo'=>true,'languages'=>['en','ur','ur-rom']]);
    if(!$r->is_demo) throw new \RuntimeException('Refusing to modify real restaurant.');
    $b=Branch::firstOrCreate(['restaurant_id'=>$r->id,'code'=>'MAIN'],['name'=>'Main branch','public_id'=>Str::uuid()]);
    $f=Floor::firstOrCreate(['restaurant_id'=>$r->id,'branch_id'=>$b->id,'name'=>'Ground floor']);
    $k=KitchenStation::firstOrCreate(['restaurant_id'=>$r->id,'branch_id'=>$b->id,'code'=>'MAIN'],['name'=>'Main kitchen']);
    User::firstOrCreate(['email'=>'owner'.($i+1).'@demo.test'],['name'=>'Demo owner','password'=>Hash::make(env('RESTAURANT_DEMO_PASSWORD')),'restaurant_id'=>$r->id,'branch_id'=>$b->id,'role_id'=>Role::where('slug','owner')->firstOrFail()->id,'public_id'=>Str::uuid()]);
    for($t=1;$t<=6;$t++) DiningTable::firstOrCreate(['branch_id'=>$b->id,'number'=>(string)$t],['restaurant_id'=>$r->id,'floor_id'=>$f->id,'public_id'=>Str::random(48),'name'=>'Table '.$t,'capacity'=>4]);
    $c=MenuCategory::firstOrCreate(['restaurant_id'=>$r->id,'slug'=>'mains'],['name'=>'Main menu','service_role'=>'main']);
    $items=[['Chicken Karahi',220000,3],['Chicken Biryani',55000,1],['Malai Boti',120000,2],['Seekh Kebab',90000,2],['Karak Chai',18000,1],['Loaded Fries',65000,2]];
    if($i===1)$items=[['Chicken Chow Mein',85000,2],['Egg Fried Rice',65000,2],['Chicken Manchurian',110000,2]];
    if($i===2)$items=[['Cold Coffee',55000,1],['Chocolate Brownie',45000,1],['Club Sandwich',85000,1]];
    foreach($items as [$dish,$price,$serves]) Product::firstOrCreate(['restaurant_id'=>$r->id,'slug'=>Str::slug($dish)],['public_id'=>Str::uuid(),'category_id'=>$c->id,'station_id'=>$k->id,'name'=>$dish,'price_minor'=>$price,'serves'=>$serves]);
   }
  });
 }
}
