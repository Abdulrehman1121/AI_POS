<?php

namespace Database\Seeders;

use App\Models\Branch;
use App\Models\CashRegister;
use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\Ingredient;
use App\Models\InventoryLocation;
use App\Models\KitchenStation;
use App\Models\MenuCategory;
use App\Models\ModifierGroup;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\RecipeItem;
use App\Models\Restaurant;
use App\Models\Role;
use App\Models\StockBatch;
use App\Models\Unit;
use App\Models\User;
use App\Services\InventoryService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class RestaurantDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment('local', 'testing') || ! env('RESTAURANT_DEMO_PASSWORD')) {
            throw new \RuntimeException('Demo seeding requires local/testing and RESTAURANT_DEMO_PASSWORD.');
        }
        DB::transaction(function () {
            $this->call(SystemRoleSeeder::class);
            foreach (['Urban Spice', 'Wok & Flame', 'Brew District'] as $i => $name) {
                $r = Restaurant::firstOrCreate(['slug' => Str::slug($name)], ['public_id' => Str::uuid(), 'name' => $name, 'is_demo' => true, 'languages' => ['en', 'ur', 'ur-rom']]);
                if (! $r->is_demo) {
                    throw new \RuntimeException('Refusing to modify real restaurant.');
                }
                $b = Branch::firstOrCreate(['restaurant_id' => $r->id, 'code' => 'MAIN'], ['name' => 'Main branch', 'public_id' => Str::uuid()]);
                CashRegister::firstOrCreate(['restaurant_id' => $r->id, 'branch_id' => $b->id, 'name' => 'Main register']);
                $f = Floor::firstOrCreate(['restaurant_id' => $r->id, 'branch_id' => $b->id, 'name' => 'Ground floor']);
                $k = KitchenStation::firstOrCreate(['restaurant_id' => $r->id, 'branch_id' => $b->id, 'code' => 'MAIN'], ['name' => 'Main kitchen']);
                User::firstOrCreate(['email' => 'owner'.($i + 1).'@demo.test'], ['name' => 'Demo owner', 'password' => Hash::make(env('RESTAURANT_DEMO_PASSWORD')), 'restaurant_id' => $r->id, 'branch_id' => $b->id, 'role_id' => Role::where('slug', 'owner')->firstOrFail()->id, 'public_id' => Str::uuid()]);
                for ($t = 1; $t <= 6; $t++) {
                    DiningTable::firstOrCreate(['branch_id' => $b->id, 'number' => (string) $t], ['restaurant_id' => $r->id, 'floor_id' => $f->id, 'public_id' => Str::random(48), 'name' => 'Table '.$t, 'capacity' => 4, 'pos_x' => 30 + (($t - 1) % 3) * 140, 'pos_y' => 35 + intdiv($t - 1, 3) * 100]);
                }
                $mains = MenuCategory::firstOrCreate(['restaurant_id' => $r->id, 'slug' => 'mains'], ['name' => 'Main menu', 'service_role' => 'main']);
                $drinks = MenuCategory::firstOrCreate(['restaurant_id' => $r->id, 'slug' => 'drinks'], ['name' => 'Drinks', 'service_role' => 'drink']);
                $sides = MenuCategory::firstOrCreate(['restaurant_id' => $r->id, 'slug' => 'sides'], ['name' => 'Sides', 'service_role' => 'side']);
                $dessert = MenuCategory::firstOrCreate(['restaurant_id' => $r->id, 'slug' => 'desserts'], ['name' => 'Desserts', 'service_role' => 'dessert']);
                $items = [['Chicken Karahi', 220000, 3], ['Chicken Biryani', 55000, 1], ['Malai Boti', 120000, 2], ['Seekh Kebab', 90000, 2], ['Karak Chai', 18000, 1], ['Loaded Fries', 65000, 2]];
                if ($i === 1) {
                    $items = [['Chicken Chow Mein', 85000, 2], ['Egg Fried Rice', 65000, 2], ['Chicken Manchurian', 110000, 2]];
                }
                if ($i === 2) {
                    $items = [['Cold Coffee', 55000, 1], ['Chocolate Brownie', 45000, 1], ['Club Sandwich', 85000, 1]];
                }
                foreach ($items as [$dish, $price, $serves]) {
                    $category = match ($dish) {
                        'Karak Chai', 'Cold Coffee' => $drinks,
                        'Loaded Fries' => $sides,
                        'Chocolate Brownie' => $dessert,
                        default => $mains,
                    };
                    $product = Product::firstOrCreate(
                        ['restaurant_id' => $r->id, 'slug' => Str::slug($dish)],
                        ['public_id' => Str::uuid(), 'category_id' => $category->id, 'station_id' => $k->id, 'name' => $dish, 'price_minor' => $price, 'serves' => $serves],
                    );
                    if ($product->category_id === $mains->id && $category->id !== $mains->id) {
                        $product->update(['category_id' => $category->id]);
                    }
                }
                if ($i === 0) {
                    $this->seedKarahiRecipe($r, $b);
                }
            }
        });
    }

    private function seedKarahiRecipe(Restaurant $restaurant, Branch $branch): void
    {
        $product = Product::query()->where('restaurant_id', $restaurant->id)->where('slug', 'chicken-karahi')->firstOrFail();
        $product->variations()->firstOrCreate(['name' => 'Regular'], ['is_default' => true]);
        $product->variations()->firstOrCreate(['name' => 'Large'], ['price_delta_minor' => 40000, 'sort' => 1]);
        $extras = ModifierGroup::query()->firstOrCreate(['restaurant_id' => $restaurant->id, 'name' => 'Karahi extras']);
        $extras->modifiers()->firstOrCreate(['name' => 'Extra naan'], ['price_delta_minor' => 10000]);
        $product->modifierGroups()->syncWithoutDetaching([$extras->id]);
        if (! $product->image_path) {
            $product->update([
                'image_path' => '/menu-assets/chicken-karahi.webp',
                'description' => $product->description ?? 'Chicken simmered in a tomato masala with ginger and green chilies.',
            ]);
        }
        $unit = Unit::query()->firstOrCreate(
            ['restaurant_id' => $restaurant->id, 'code' => 'g'],
            ['name' => 'Gram', 'dimension' => 'mass', 'to_base_micro' => 1000000],
        );
        $ingredient = Ingredient::query()->firstOrCreate(
            ['restaurant_id' => $restaurant->id, 'sku' => 'DEMO-CHICKEN'],
            ['name' => 'Chicken', 'unit_id' => $unit->id, 'cost_per_base_minor' => 80, 'reorder_level' => 1000],
        );
        $location = InventoryLocation::query()->firstOrCreate(
            ['restaurant_id' => $restaurant->id, 'branch_id' => $branch->id, 'name' => 'Kitchen store'],
            ['is_default' => true],
        );
        $recipe = Recipe::query()->firstOrCreate([
            'restaurant_id' => $restaurant->id, 'product_id' => $product->id, 'version' => 1,
        ]);
        RecipeItem::query()->firstOrCreate(['recipe_id' => $recipe->id, 'ingredient_id' => $ingredient->id], ['quantity_base' => 600]);
        if (! StockBatch::query()->where('location_id', $location->id)->where('ingredient_id', $ingredient->id)->exists()) {
            app(InventoryService::class)->receive($restaurant->id, $branch->id, $location->id, $ingredient->id, 100000, 80, null, 'opening');
        }
    }
}
