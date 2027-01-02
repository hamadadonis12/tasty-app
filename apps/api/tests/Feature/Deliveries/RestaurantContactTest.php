<?php

declare(strict_types=1);

namespace Tests\Feature\Deliveries;

use App\Domain\Deliveries\DeliveryStage;
use App\Models\Branch;
use App\Models\CallSession;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderChatMessage;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The restaurant's messages and calls with an order's driver and customer
 * (owner request, Dec 2026): restaurant and driver both ways; restaurant to
 * customer only, the customer answering but never starting.
 */
final class RestaurantContactTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $rivalOwner;

    private User $customerUser;

    private Driver $driver;

    private Order $order;

    private Delivery $delivery;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Queue::fake();

        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $branch = Branch::factory()->create(['restaurant_id' => $restaurant->id, 'name' => 'Gombe']);
        $this->owner = User::factory()->owner()->create(['name' => 'Didier Kabasele']);
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $restaurant->id, 'user_id' => $this->owner->id]);

        $rival = Restaurant::factory()->create();
        Branch::factory()->create(['restaurant_id' => $rival->id]);
        $this->rivalOwner = User::factory()->owner()->create();
        RestaurantUser::factory()->owner()->create(['restaurant_id' => $rival->id, 'user_id' => $this->rivalOwner->id]);

        $this->customerUser = User::factory()->create(['name' => 'Marie Kanku']);
        $customer = Customer::factory()->create(['user_id' => $this->customerUser->id, 'name' => 'Marie Kanku']);
        $this->driver = Driver::factory()->readyInGombe()->create();
        $this->driver->user->forceFill(['name' => 'Sylvie Mbuyi'])->save();

        $this->order = Order::factory()->create(['branch_id' => $branch->id, 'customer_id' => $customer->id, 'status' => 'preparing']);
        $this->delivery = Delivery::factory()->forOrder($this->order)->create([
            'driver_id' => $this->driver->id,
            'stage' => DeliveryStage::ToRestaurant,
            'assigned_at' => now()->subMinutes(5),
        ]);
    }

    private function owner(string $thread, string $suffix = ''): string
    {
        return "/api/v1/owner/orders/{$this->order->public_id}/chat/{$thread}{$suffix}";
    }

    #[Test]
    public function the_restaurant_and_the_driver_write_to_each_other(): void
    {
        $this->actingAs($this->owner)->postJson($this->owner('driver'), ['text' => 'Ready in 5, call me on +243 812 345 678'])
            ->assertCreated()->assertJsonPath('data.from', 'restaurant')->assertJsonPath('data.masked', true);

        // The driver writes back from the delivery, and sees the branch's name.
        $this->actingAs($this->driver->user)->postJson("/api/v1/driver/delivery/{$this->delivery->public_id}/restaurant-chat", ['quick_reply' => 'at_restaurant_now'])
            ->assertCreated();
        $view = $this->actingAs($this->driver->user)->getJson("/api/v1/driver/delivery/{$this->delivery->public_id}/restaurant-chat")
            ->assertOk()->assertJsonPath('data.other.first_name', 'Gombe')->assertJsonPath('data.can_write', true)->json('data');
        $this->assertStringNotContainsString('812', $view['messages'][0]['text']);

        $this->actingAs($this->owner)->getJson($this->owner('driver'))
            ->assertOk()->assertJsonPath('data.other.first_name', 'Sylvie')->assertJsonPath('data.unread', 1)
            ->assertJsonPath('data.unread_by_thread.driver', 1);

        // Another restaurant cannot read it.
        $this->actingAs($this->rivalOwner)->getJson($this->owner('driver'))->assertNotFound();
    }

    #[Test]
    public function support_sees_the_restaurants_threads_on_the_order_chat(): void
    {
        $this->actingAs($this->owner)->postJson($this->owner('driver'), ['text' => 'Ready in 5'])->assertCreated();
        $this->actingAs($this->driver->user)->postJson("/api/v1/driver/delivery/{$this->delivery->public_id}/restaurant-chat", ['text' => 'On my way'])->assertCreated();
        $this->actingAs($this->owner)->postJson($this->owner('customer'), ['text' => 'No more fries, chips instead?'])->assertCreated();

        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson("/api/v1/admin/orders/{$this->order->public_id}/chat?reason=Complaint")
            ->assertOk()
            ->assertJsonCount(3, 'data.restaurant_messages')
            ->assertJsonPath('data.restaurant_messages.0.thread', 'driver')
            ->assertJsonPath('data.restaurant_messages.0.sender_name', 'Burger Lab')
            ->assertJsonPath('data.restaurant_messages.1.sender_name', 'Sylvie')
            ->assertJsonPath('data.restaurant_messages.2.thread', 'customer');
    }

    #[Test]
    public function the_driver_may_write_first_to_the_restaurant(): void
    {
        $this->actingAs($this->driver->user)->postJson("/api/v1/driver/delivery/{$this->delivery->public_id}/restaurant-chat", ['text' => 'Where do I park?'])
            ->assertCreated();
        $this->assertSame(1, OrderChatMessage::query()->where('thread', 'driver')->count());
    }

    #[Test]
    public function the_customer_answers_the_restaurant_but_never_writes_first(): void
    {
        $path = "/api/v1/customer/orders/{$this->order->public_id}/restaurant-chat";

        $this->actingAs($this->customerUser)->getJson($path)->assertOk()->assertJsonPath('data.can_write', false);
        $this->actingAs($this->customerUser)->postJson($path, ['text' => 'Hello?'])
            ->assertStatus(409)->assertJsonPath('error.details.reason', 'restaurant_starts');

        $this->actingAs($this->owner)->postJson($this->owner('customer'), ['quick_reply' => 'item_ran_out'])->assertCreated();

        $this->actingAs($this->customerUser)->getJson($path)->assertOk()
            ->assertJsonPath('data.can_write', true)->assertJsonPath('data.other.first_name', 'Gombe');
        $this->actingAs($this->customerUser)->postJson($path, ['quick_reply' => 'ok_swap'])->assertCreated();

        $this->actingAs($this->owner)->getJson($this->owner('customer'))->assertOk()
            ->assertJsonPath('data.other.first_name', 'Marie')->assertJsonPath('data.unread', 1);
    }

    #[Test]
    public function the_restaurant_calls_the_driver_and_the_customer(): void
    {
        $call = $this->actingAs($this->owner)->postJson("/api/v1/owner/orders/{$this->order->public_id}/calls/driver")
            ->assertCreated()->assertJsonPath('data.me', 'restaurant')->assertJsonPath('data.other.first_name', 'Sylvie')->json('data');

        // The driver's phone rings with the branch's name.
        $this->actingAs($this->driver->user)->getJson('/api/v1/calls/current')->assertOk()
            ->assertJsonPath('data.id', $call['id'])->assertJsonPath('data.other.first_name', 'Gombe')->assertJsonPath('data.me', 'driver');
        $this->actingAs($this->driver->user)->postJson("/api/v1/calls/{$call['id']}/accept")->assertOk()->assertJsonPath('data.status', 'active');
        $this->actingAs($this->owner)->postJson("/api/v1/calls/{$call['id']}/end")->assertOk()->assertJsonPath('data.status', 'ended');

        $this->actingAs($this->owner)->postJson("/api/v1/owner/orders/{$this->order->public_id}/calls/customer")
            ->assertCreated()->assertJsonPath('data.other.first_name', 'Marie');
    }

    #[Test]
    public function the_driver_calls_the_branch_and_whoever_answers_there_takes_it(): void
    {
        $call = $this->actingAs($this->driver->user)->postJson("/api/v1/driver/delivery/{$this->delivery->public_id}/calls/restaurant")
            ->assertCreated()->assertJsonPath('data.other.first_name', 'Gombe')->json('data');

        $this->assertNull(CallSession::query()->where('public_id', $call['id'])->value('callee_user_id'));

        // Ringing at the branch: its staff see it; another restaurant does not.
        $this->actingAs($this->rivalOwner)->getJson('/api/v1/calls/current')->assertOk()->assertJsonPath('data', null);
        $this->actingAs($this->rivalOwner)->postJson("/api/v1/calls/{$call['id']}/accept")->assertNotFound();
        $this->actingAs($this->owner)->getJson('/api/v1/calls/current')->assertOk()
            ->assertJsonPath('data.me', 'restaurant')->assertJsonPath('data.direction', 'incoming')->assertJsonPath('data.other.first_name', 'Sylvie');

        $this->actingAs($this->owner)->postJson("/api/v1/calls/{$call['id']}/accept")->assertOk()->assertJsonPath('data.status', 'active');
        $this->assertSame($this->owner->id, (int) CallSession::query()->where('public_id', $call['id'])->value('callee_user_id'));
    }

    #[Test]
    public function the_customer_has_no_way_to_call_the_restaurant(): void
    {
        $this->assertFalse(collect(app('router')->getRoutes()->getRoutes())->contains(
            fn ($route): bool => str_starts_with($route->uri(), 'api/v1/customer/') && str_contains($route->uri(), 'calls/restaurant'),
        ));
    }
}
