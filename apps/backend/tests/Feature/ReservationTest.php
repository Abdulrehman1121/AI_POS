<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\DiningTable;
use App\Models\Floor;
use App\Models\User;
use Database\Seeders\RestaurantDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReservationTest extends TestCase
{
    use RefreshDatabase;

    public function test_reservation_holds_a_table_and_can_be_seated_in_its_window(): void
    {
        putenv('RESTAURANT_DEMO_PASSWORD=local-validation-only');
        $this->seed(RestaurantDemoSeeder::class);
        $owner = User::query()->where('email', 'owner1@demo.test')->firstOrFail();
        $this->withToken($this->postJson('/api/login', ['email' => $owner->email, 'password' => 'local-validation-only'])
            ->assertOk()->json('token'));
        $table = DiningTable::query()->where('branch_id', $owner->branch_id)->firstOrFail();
        $foreignFloor = Floor::query()->where('restaurant_id', '!=', $owner->restaurant_id)->firstOrFail();
        $layout = ['name' => 'Window table', 'number' => $table->number, 'capacity' => 4, 'shape' => 'round', 'pos_x' => 160, 'pos_y' => 40];
        $this->postJson('/api/staff/floor-plan/tables/'.$table->id, $layout + ['floor_id' => $foreignFloor->id])->assertNotFound();
        $this->postJson('/api/staff/floor-plan/tables/'.$table->id, $layout + ['floor_id' => $table->floor_id])
            ->assertOk()->assertJsonPath('public_id', $table->public_id);

        $time = now('Asia/Karachi');
        $payload = [
            'guest_name' => 'First group', 'party_size' => 3, 'dining_table_id' => $table->id,
            'starts_at' => $time->copy()->subMinutes(5)->format('Y-m-d\TH:i'),
            'ends_at' => $time->copy()->addHour()->format('Y-m-d\TH:i'),
        ];
        $id = $this->postJson('/api/staff/reservations', $payload)->assertSuccessful()->json('id');
        $this->postJson('/api/staff/reservations', $payload)->assertSuccessful()->assertJsonPath('id', $id);
        $this->postJson('/api/staff/reservations', array_replace($payload, ['guest_name' => 'Overlap']))->assertConflict();
        $this->postJson('/api/staff/tables/'.$table->id.'/open', ['guests' => 2])->assertConflict();
        $this->postJson('/api/staff/reservations/'.$id.'/seat')->assertOk()->assertJsonStructure(['session_id', 'pin']);
        $this->assertDatabaseHas('reservations', ['id' => $id, 'status' => 'seated']);
        $this->assertDatabaseHas('table_sessions', ['dining_table_id' => $table->id, 'guest_count' => 3, 'status' => 'open']);
    }
}
