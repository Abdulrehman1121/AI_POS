<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RestaurantProvisioningTest extends TestCase
{
    use RefreshDatabase;

    public function test_provisioning_creates_an_owner_without_loading_demo_records(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'restaurant-owner-');
        file_put_contents($file, "initial-test-password\n");
        try {
            $arguments = ['restaurant' => 'New Kitchen', 'owner_email' => 'owner@example.test', '--password-file' => $file];
            $this->artisan('restaurant:provision', $arguments)->assertSuccessful();
            $this->artisan('restaurant:provision', $arguments)->assertFailed();
        } finally {
            unlink($file);
        }

        $restaurant = Restaurant::query()->sole();
        $owner = User::query()->sole();
        $this->assertFalse($restaurant->is_demo);
        $this->assertSame('owner', $owner->role->slug);
        $this->assertTrue(Hash::check('initial-test-password', $owner->password));
        $this->assertDatabaseCount('dining_tables', 1);
        $this->assertDatabaseCount('cash_registers', 1);
        $this->assertDatabaseCount('products', 0);

        $token = $this->postJson('/api/login', ['email' => $owner->email, 'password' => 'initial-test-password'])
            ->assertOk()->json('token');
        $this->withToken($token);
        $data = ['name' => 'Cashier', 'email' => 'cashier@example.test', 'password' => 'initial-cashier-password'];
        $this->postJson('/api/staff/team', $data + ['role' => 'platform_admin'])->assertUnprocessable();
        $cashier = $this->postJson('/api/staff/team', $data + ['role' => 'cashier'])->assertOk()->json('id');
        $this->postJson('/api/staff/team/'.$owner->id.'/access', ['active' => false])->assertNotFound();

        $operator = User::query()->findOrFail($cashier);
        $oldToken = $operator->createToken('test')->plainTextToken;
        $this->postJson('/api/staff/team/'.$cashier.'/password', ['password' => 'replacement-test-password'])->assertNoContent();
        $this->assertSame(0, $operator->tokens()->count());
        $this->app['auth']->forgetGuards();
        $this->withToken($oldToken)->getJson('/api/staff/orders')->assertUnauthorized();
        $this->postJson('/api/login', ['email' => $operator->email, 'password' => $data['password']])->assertUnauthorized();
        $newToken = $this->postJson('/api/login', ['email' => $operator->email, 'password' => 'replacement-test-password'])
            ->assertOk()->json('token');
        $this->app['auth']->forgetGuards();
        $this->withToken($newToken)->getJson('/api/staff/team')->assertForbidden();
        $this->getJson('/api/staff/orders')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson('/api/staff/team/'.$cashier.'/access', ['active' => false])->assertNoContent();
        $this->assertDatabaseHas('users', ['id' => $cashier, 'is_active' => false]);
        $this->assertSame(0, $operator->tokens()->count());
    }
}
