<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Restaurant;
use App\Services\EdgeOrderArchive;
use App\Services\OutboxService;
use App\Support\DomainException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class EdgeOrderArchiveTest extends TestCase
{
    use RefreshDatabase;

    public function test_receiver_replays_identically_and_refuses_conflicting_source_data(): void
    {
        $source = (string) Str::uuid();
        $token = str_repeat('test', 10);
        config(['edge_sync.receive' => true, 'edge_sync.source_id' => $source, 'edge_sync.token' => $token]);
        $event = [
            'sequence' => 1, 'public_id' => (string) Str::uuid(), 'number' => 'ORD-EDGE-1',
            'total_minor' => 100, 'channel' => 'qr',
        ];
        $batch = ['source_id' => $source, 'events' => [$event]];
        $url = '/api/edge-sync/orders';
        $this->postJson($url, $batch)->assertUnauthorized();
        $this->withToken($token)->postJson($url, $batch)->assertOk()->assertExactJson(['accepted' => [1]]);
        $this->withToken($token)->postJson($url, $batch)->assertOk()->assertExactJson(['accepted' => [1]]);
        $this->withToken($token)->postJson($url, ['source_id' => $source, 'events' => [array_replace($event, ['total_minor' => 200])]])
            ->assertConflict();
        $this->withToken($token)->postJson($url, array_replace($batch, ['source_id' => (string) Str::uuid()]))->assertForbidden();
        $this->assertDatabaseCount('archived_edge_orders', 1);
        $this->assertDatabaseCount('orders', 0);
    }

    public function test_sender_preserves_pending_events_during_a_lost_acknowledgement(): void
    {
        $restaurant = Restaurant::query()->create(['public_id' => Str::uuid(), 'name' => 'Test edge', 'slug' => 'test-edge']);
        config([
            'edge_sync.source_id' => (string) Str::uuid(),
            'edge_sync.token' => str_repeat('test', 10),
            'edge_sync.destination' => 'https://archive.example.test',
        ]);
        app(OutboxService::class)->record((int) $restaurant->id, null, 'order.placed', [
            'public_id' => (string) Str::uuid(), 'number' => 'ORD-EDGE-1', 'channel' => 'qr', 'total_minor' => 100,
            'private_note' => 'Never leave this edge',
        ]);
        $original = null;
        $attempts = 0;
        Http::fake(function ($request) use (&$attempts, &$original) {
            $attempts++;
            $data = $request->data();
            $this->assertArrayNotHasKey('private_note', $data['events'][0]);
            if ($attempts === 1) {
                $original = $data;

                return Http::response(['accepted' => []], 503);
            }
            $this->assertSame($original, $data);

            return Http::response(['accepted' => [1]]);
        });
        try {
            app(EdgeOrderArchive::class)->send($restaurant);
            $this->fail('Expected an archive delivery failure.');
        } catch (DomainException $exception) {
            $this->assertSame(503, $exception->status);
        }
        $this->assertDatabaseHas('outbox_events', ['restaurant_id' => $restaurant->id, 'status' => 'pending', 'attempts' => 1]);
        $this->travel(5)->seconds();
        $this->assertSame(1, app(EdgeOrderArchive::class)->send($restaurant));
        $this->assertSame(0, app(EdgeOrderArchive::class)->send($restaurant));
        $this->assertDatabaseHas('outbox_events', ['restaurant_id' => $restaurant->id, 'status' => 'sent']);
    }
}
