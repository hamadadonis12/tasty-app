<?php

declare(strict_types=1);

namespace Tests\Feature\Dispatch;

use App\Application\Customers\OtpService;
use App\Application\Orders\OrderStateMachine;
use App\Domain\Customers\OtpPurpose;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Orders\OrderStatus;
use App\Domain\Providers\SmsSender;
use App\Jobs\DispatchReadyOrder;
use App\Jobs\SendOtpSms;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Rows 3 and 55: a ready order gets a driver without anybody pressing a
 * button, and an order nobody could take is not forgotten.
 */
final class AutomaticDispatchTest extends TestCase
{
    use RefreshDatabase;

    private Branch $gombe;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-09-21 09:00:00', 'UTC'));

        $restaurant = Restaurant::factory()->create();
        $this->gombe = Branch::factory()->create(['restaurant_id' => $restaurant->id]);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create(['branch_id' => $this->gombe->id]);
        }

        $this->owner = User::factory()->owner()->create();
        RestaurantUser::create(['restaurant_id' => $restaurant->id, 'user_id' => $this->owner->id, 'role' => 'owner']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function preparingOrder(): Order
    {
        return Order::factory()->create(['branch_id' => $this->gombe->id, 'status' => OrderStatus::Preparing->value]);
    }

    private function markReady(Order $order): void
    {
        $this->actingAs($this->owner)
            ->postJson("/api/v1/owner/orders/{$order->public_id}/stage", ['to_status' => 'ready'])
            ->assertOk();
    }

    #[Test]
    public function marking_an_order_ready_offers_it_to_a_driver(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        $order = $this->preparingOrder();

        $this->markReady($order);

        $delivery = Delivery::where('order_id', $order->id)->sole();
        $this->assertSame(1, $delivery->offers()->where('driver_id', $driver->id)->where('status', 'offered')->count());
    }

    #[Test]
    public function an_order_nobody_could_take_is_offered_when_a_driver_comes_online(): void
    {
        $order = $this->preparingOrder();

        $this->markReady($order);

        // Nobody online: a delivery exists and nobody is being asked.
        $delivery = Delivery::where('order_id', $order->id)->sole();
        $this->assertSame(0, $delivery->offers()->count());

        // The operator's queue shows it - before, it was invisible there
        // because it had a delivery.
        $this->actingAs(User::factory()->admin()->create())
            ->getJson('/api/v1/admin/orders/awaiting-dispatch')
            ->assertJsonPath('data.0.reference', $order->reference);

        // A driver comes online, and the next sweep offers it to them.
        $driver = Driver::factory()->readyInGombe()->create();
        Carbon::setTestNow(now()->addMinute());
        Artisan::call('dispatch:sweep');

        $this->assertSame(1, $delivery->offers()->where('driver_id', $driver->id)->count());
        $this->assertSame(1, Delivery::where('order_id', $order->id)->count(), 'A second delivery was created.');
    }

    #[Test]
    public function an_operator_can_resend_a_starved_delivery_without_duplicating_it(): void
    {
        $order = $this->preparingOrder();
        $this->markReady($order);

        $driver = Driver::factory()->readyInGombe()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->postJson("/api/v1/admin/orders/{$order->public_id}/dispatch")
            ->assertCreated()
            ->assertJsonPath('data.offers', 1);

        $this->assertSame(1, Delivery::where('order_id', $order->id)->count());
        $this->assertSame(1, Delivery::where('order_id', $order->id)->sole()
            ->offers()->where('driver_id', $driver->id)->count());
    }

    #[Test]
    public function a_ready_transition_that_rolls_back_starts_nothing(): void
    {
        Driver::factory()->readyInGombe()->create();
        $order = $this->preparingOrder();

        try {
            DB::transaction(function () use ($order): void {
                app(OrderStateMachine::class)->kitchenTransition($order, OrderStatus::Ready, $this->owner);

                throw new RuntimeException('something later in the request failed');
            });
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertSame(0, Delivery::count());
    }

    #[Test]
    public function the_last_retry_ends_quietly_instead_of_failing(): void
    {
        // Audit NF-046: no driver anywhere, so the order keeps waiting.
        $order = Order::factory()->ready()->create(['branch_id' => $this->gombe->id]);

        $early = (new DispatchReadyOrder($order->id))->withFakeQueueInteractions();
        app()->call([$early, 'handle']);
        $early->assertReleased(30);

        $last = (new DispatchReadyOrder($order->id))->withFakeQueueInteractions();
        $last->job->attempts = $last->tries;
        app()->call([$last, 'handle']);
        $last->assertNotReleased();
        $last->assertNotFailed();
    }

    #[Test]
    public function automatic_dispatch_can_be_switched_off(): void
    {
        config(['dispatch.auto_dispatch' => false]);
        Driver::factory()->readyInGombe()->create();
        $order = $this->preparingOrder();

        $this->markReady($order);

        $this->assertSame(0, Delivery::count());
    }

    #[Test]
    public function a_real_provider_sends_the_code_from_a_worker_encrypted(): void
    {
        Queue::fake();

        $this->app->instance(SmsSender::class, new class implements SmsSender
        {
            public function send(string $e164Phone, string $message): array
            {
                throw new RuntimeException('must not be called inline');
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function name(): string
            {
                return 'real-provider';
            }
        });
        $this->app->forgetInstance(OtpService::class);

        $result = app(OtpService::class)->issue(PhoneNumber::parse('+243850000001'), OtpPurpose::Login);

        $this->assertTrue($result['queued']);
        $this->assertNull($result['sent'], 'A queued message must not be reported as delivered.');

        Queue::assertPushed(SendOtpSms::class, fn (SendOtpSms $job) => $job->phone === '+243850000001');
        $this->assertContains(ShouldBeEncrypted::class, class_implements(SendOtpSms::class));
    }
}
