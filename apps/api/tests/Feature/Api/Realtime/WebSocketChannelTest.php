<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Realtime;

use App\Application\Realtime\EventBus;
use App\Domain\Providers\RealtimeTransport;
use App\Infrastructure\Realtime\RealtimeBroadcast;
use App\Infrastructure\Realtime\ReverbRealtimeTransport;
use App\Models\Branch;
use App\Models\Driver;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Row 20: the realtime push now reaches WebSocket clients, and only the ones
 * entitled to hear it.
 *
 * Verified separately against a running Reverb server with a real WebSocket
 * client: an owner's write arrived on the subscribed branch channel 63 ms
 * later, and a driver asking for the same channel was refused with 403.
 */
final class WebSocketChannelTest extends TestCase
{
    use RefreshDatabase;

    private Branch $branch;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();

        config([
            'realtime.transport' => 'reverb',
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-key',
            'broadcasting.connections.reverb.secret' => 'test-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
        ]);

        // Channel rules attach to whichever broadcaster is the default when
        // they are registered, which in the test environment was the null
        // one. A deployment sets BROADCAST_CONNECTION before boot.
        require base_path('routes/channels.php');

        $restaurant = Restaurant::factory()->create();
        $this->branch = Branch::factory()->create(['restaurant_id' => $restaurant->id]);
        $this->owner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $restaurant->id, 'user_id' => $this->owner->id]);
    }

    private function authorise(User $user, string $channel): TestResponse
    {
        return $this->actingAs($user)->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => $channel,
        ]);
    }

    #[Test]
    public function an_owner_may_join_their_own_branch_channel(): void
    {
        $this->authorise($this->owner, "private-branch.{$this->branch->id}")
            ->assertOk()
            ->assertJsonStructure(['auth']);
    }

    #[Test]
    public function nobody_else_may_join_it(): void
    {
        $channel = "private-branch.{$this->branch->id}";

        $this->authorise(Driver::factory()->create()->user, $channel)->assertStatus(403);
        $this->authorise(User::factory()->owner()->create(), $channel)->assertStatus(403);
    }

    #[Test]
    public function staff_moved_off_a_branch_cannot_subscribe_to_it_at_once(): void
    {
        // Review L11: who may join was remembered for a minute.
        $other = Branch::factory()->create(['restaurant_id' => $this->branch->restaurant_id]);
        $staff = User::factory()->staff()->create();
        $membership = RestaurantUser::factory()->staff()->create(['restaurant_id' => $this->branch->restaurant_id, 'user_id' => $staff->id]);
        $membership->branches()->attach([$this->branch->id, $other->id]);

        $this->authorise($staff, "private-branch.{$other->id}")->assertOk();

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->owner)->patchJson("/api/v1/owner/restaurants/{$this->branch->restaurant->public_id}/staff/{$staff->public_id}", [
            'branch_ids' => [$this->branch->public_id],
        ])->assertOk();

        $this->forgetAuthenticatedUser();
        $this->authorise($staff, "private-branch.{$other->id}")->assertStatus(403);
        $this->authorise($staff, "private-branch.{$this->branch->id}")->assertOk();

        // And removed from the restaurant altogether.
        $membership->delete();
        $this->authorise($staff, "private-branch.{$this->branch->id}")->assertStatus(403);
    }

    #[Test]
    public function clients_cannot_send_events_to_each_other(): void
    {
        // Review L11: "members" let any subscriber whisper to the channel.
        $this->assertSame('none', config('reverb.apps.apps.0.accept_client_events_from'));
    }

    #[Test]
    public function a_driver_may_join_their_own_channel_and_not_anothers(): void
    {
        $mine = Driver::factory()->create();
        $theirs = Driver::factory()->create();

        $this->authorise($mine->user, "private-driver.{$mine->id}")->assertOk();
        $this->authorise($mine->user, "private-driver.{$theirs->id}")->assertStatus(403);
    }

    #[Test]
    public function the_feed_names_the_channels_a_client_may_join(): void
    {
        $channels = $this->actingAs($this->owner)->getJson('/api/v1/events')->json('data.channels');

        $this->assertContains("private-branch.{$this->branch->id}", $channels);
        $this->assertContains("private-user.{$this->owner->id}", $channels);
    }

    #[Test]
    public function the_feed_says_where_the_socket_is_so_clients_can_listen(): void
    {
        // Audit G-20: nothing connected, because nothing was told where to.
        $this->actingAs($this->owner)->getJson('/api/v1/events')
            ->assertOk()
            ->assertJsonPath('data.socket.key', 'test-key')
            ->assertJsonPath('data.socket.path', '/app/test-key')
            ->assertJsonPath('data.socket.url', null)
            ->assertJsonPath('data.socket.protocol', 7);

        config(['realtime.public_socket_url' => 'wss://live.tastylife.test/']);
        $this->forgetAuthenticatedUser();

        $this->actingAs($this->owner)->getJson('/api/v1/events')
            ->assertJsonPath('data.socket.url', 'wss://live.tastylife.test/app/test-key');

        // Polling only: no socket offered.
        config(['realtime.transport' => 'redis']);
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->owner)->getJson('/api/v1/events')->assertJsonPath('data.socket', null);
    }

    #[Test]
    public function an_event_is_broadcast_privately_to_its_audience(): void
    {
        Event::fake([RealtimeBroadcast::class]);
        $this->app->forgetInstance(RealtimeTransport::class);
        $this->app->forgetInstance(EventBus::class);

        $this->assertInstanceOf(ReverbRealtimeTransport::class, app(RealtimeTransport::class));

        app(EventBus::class)->publish('order.changed', ['reference' => 'TL-X'], [['branch', $this->branch->id]]);

        Event::assertDispatched(RealtimeBroadcast::class, function (RealtimeBroadcast $event): bool {
            $channel = $event->broadcastOn();

            return $channel instanceof PrivateChannel
                && $channel->name === "private-branch.{$this->branch->id}"
                && $event->broadcastAs() === 'order.changed'
                && $event->broadcastWith()['reference'] === 'TL-X';
        });
    }

    #[Test]
    public function an_administrator_may_join_the_operations_channel_and_nobody_else(): void
    {
        // G-20: the operations console hears that something moved.
        $admin = User::factory()->admin()->create();

        $this->authorise($admin, 'private-operations')->assertOk()->assertJsonStructure(['auth']);
        $this->assertContains('private-operations', $this->actingAs($admin)->getJson('/api/v1/events')->json('data.channels'));

        $this->forgetAuthenticatedUser();
        $this->authorise($this->owner, 'private-operations')->assertStatus(403);
        $this->authorise(Driver::factory()->create()->user, 'private-operations')->assertStatus(403);
        $this->assertNotContains('private-operations', $this->actingAs($this->owner)->getJson('/api/v1/events')->json('data.channels'));
    }

    #[Test]
    public function the_operations_channel_hears_only_that_something_moved(): void
    {
        Event::fake([RealtimeBroadcast::class]);
        $this->app->forgetInstance(RealtimeTransport::class);
        $this->app->forgetInstance(EventBus::class);

        app(EventBus::class)->publish('order.changed', ['reference' => 'TL-X', 'order_id' => 'abc'], [['branch', $this->branch->id]]);
        // A driver's offer is not the console's business.
        app(EventBus::class)->publish('offer.created', ['delivery_id' => 'd-1'], [['driver', 1]]);

        $operations = [];
        Event::assertDispatched(RealtimeBroadcast::class, function (RealtimeBroadcast $event) use (&$operations): bool {
            if ($event->broadcastOn()->name === 'private-operations') {
                $operations[] = [$event->broadcastAs(), array_keys($event->broadcastWith())];
            }

            return true;
        });

        // The event's type and id: no reference, no order id.
        $this->assertSame([['order.changed', ['event_id']]], $operations);
    }
}
