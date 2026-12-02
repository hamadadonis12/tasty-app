<?php

declare(strict_types=1);

namespace Tests\Feature\Deliveries;

use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Drivers\KycService;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Drivers\KycStatus;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class DeliveryStageTest extends TestCase
{
    use RefreshDatabase;

    private DeliveryStateMachine $stages;

    private Driver $driver;

    private Delivery $delivery;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->stages = app(DeliveryStateMachine::class);

        $branch = Branch::factory()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $branch->id]);
        $this->driver = Driver::factory()->readyInGombe()->create();

        $delivery = app(DispatchService::class)->dispatch($order);
        $offer = $delivery->offers()->sole();
        $this->delivery = app(OfferAcceptance::class)->accept($offer, $this->driver);
    }

    #[Test]
    public function a_driver_walks_the_whole_pickup_and_dropoff_path(): void
    {
        $delivery = $this->delivery;

        foreach ([
            DeliveryStage::ToRestaurant,
            DeliveryStage::AtRestaurant,
            DeliveryStage::PickedUp,
            DeliveryStage::ToCustomer,
            DeliveryStage::Arrived,
            DeliveryStage::Handover,
        ] as $stage) {
            $delivery = $this->stages->advance($delivery, $stage, $this->driver);
            $this->assertSame($stage, $delivery->stage);
        }

        $this->assertNotNull($delivery->picked_up_at);

        // One event per accepted move, plus the assignment itself.
        $this->assertSame(7, $delivery->events()->count());
    }

    #[Test]
    public function every_stage_offers_exactly_one_action(): void
    {
        foreach ([
            DeliveryStage::Assigned,
            DeliveryStage::ToRestaurant,
            DeliveryStage::AtRestaurant,
            DeliveryStage::PickedUp,
            DeliveryStage::ToCustomer,
            DeliveryStage::Arrived,
        ] as $stage) {
            $this->assertCount(
                1,
                $stage->allowedNext(),
                "{$stage->value} should offer exactly one next step"
            );
            $this->assertNotNull($stage->primaryAction(), "{$stage->value} needs a primary action");
        }
    }

    #[Test]
    public function skipping_a_stage_is_refused_with_the_allowed_options(): void
    {
        try {
            $this->stages->advance($this->delivery, DeliveryStage::PickedUp, $this->driver);
            $this->fail('A driver must not skip straight to picked up.');
        } catch (DomainException $e) {
            $this->assertSame('INVALID_STAGE_TRANSITION', $e->errorCode->value);
            $this->assertSame('assigned', $e->details['from']);
            $this->assertSame(['toRestaurant'], $e->details['allowed']);
        }

        $this->assertSame(DeliveryStage::Assigned, $this->delivery->fresh()->stage);
    }

    #[Test]
    public function going_backwards_is_refused(): void
    {
        $delivery = $this->stages->advance($this->delivery, DeliveryStage::ToRestaurant, $this->driver);

        $this->expectException(DomainException::class);
        $this->stages->advance($delivery, DeliveryStage::Assigned, $this->driver);
    }

    #[Test]
    public function repeating_a_stage_does_not_duplicate_the_event(): void
    {
        $this->stages->advance($this->delivery, DeliveryStage::ToRestaurant, $this->driver);
        $this->stages->advance($this->delivery->fresh(), DeliveryStage::ToRestaurant, $this->driver);
        $this->stages->advance($this->delivery->fresh(), DeliveryStage::ToRestaurant, $this->driver);

        $this->assertSame(
            1,
            $this->delivery->events()->where('to_stage', 'toRestaurant')->count()
        );
    }

    #[Test]
    public function another_driver_cannot_advance_someone_elses_delivery(): void
    {
        $other = Driver::factory()->readyInGombe()->create();

        try {
            $this->stages->advance($this->delivery, DeliveryStage::ToRestaurant, $other);
            $this->fail('A delivery must only be advanced by its own driver.');
        } catch (DomainException $e) {
            $this->assertSame('NOT_FOUND', $e->errorCode->value);
        }
    }

    #[Test]
    public function handover_has_no_next_step_a_driver_can_take(): void
    {
        // The only way out of Handover is a verified customer code. If tapping
        // could complete a delivery, the code would be decoration.
        $this->assertSame([], DeliveryStage::Handover->allowedNext());
        $this->assertNull(DeliveryStage::Handover->primaryAction());

        $delivery = $this->delivery;
        foreach ([
            DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant, DeliveryStage::PickedUp,
            DeliveryStage::ToCustomer, DeliveryStage::Arrived, DeliveryStage::Handover,
        ] as $stage) {
            $delivery = $this->stages->advance($delivery, $stage, $this->driver);
        }

        $this->expectException(DomainException::class);
        $this->stages->advance($delivery, DeliveryStage::Delivered, $this->driver);
    }

    #[Test]
    public function an_admin_cancels_with_a_reason_and_it_is_audited(): void
    {
        $admin = User::factory()->admin()->create();

        $cancelled = $this->stages->cancel($this->delivery, $admin, 'Restaurant closed unexpectedly');

        $this->assertSame(DeliveryStage::Cancelled, $cancelled->stage);
        $this->assertSame('Restaurant closed unexpectedly', $cancelled->cancellation_reason);

        $audit = AuditLog::where('action', 'delivery.cancelled')->sole();
        $this->assertSame($admin->id, $audit->actor_id);
        $this->assertSame('Restaurant closed unexpectedly', $audit->reason);
        $this->assertSame('assigned', $audit->before['stage']);

        // And the driver is free again.
        $this->assertNotNull($this->driver->fresh()->idle_since);
    }

    #[Test]
    public function cancelling_without_a_reason_is_refused(): void
    {
        $admin = User::factory()->admin()->create();

        foreach (['', '   ', "\n\t "] as $blank) {
            try {
                $this->stages->cancel($this->delivery, $admin, $blank);
                $this->fail('A blank reason must not be accepted.');
            } catch (DomainException $e) {
                $this->assertSame('VALIDATION_FAILED', $e->errorCode->value);
            }
        }

        $this->assertSame(DeliveryStage::Assigned, $this->delivery->fresh()->stage);
        $this->assertSame(0, AuditLog::where('action', 'delivery.cancelled')->count());
    }

    #[Test]
    public function reassigning_opens_a_new_delivery_and_keeps_the_old_one_readable(): void
    {
        $admin = User::factory()->admin()->create();
        $original = $this->delivery;

        $replacement = $this->stages->reassign($original, $admin, 'Driver broke down');

        // The original is closed, not rewritten: which driver held the order
        // and for how long is exactly what an investigation needs.
        $this->assertSame(DeliveryStage::Reassigned, $original->fresh()->stage);
        $this->assertSame($this->driver->id, $original->fresh()->driver_id);

        $this->assertSame(DeliveryStage::OfferPending, $replacement->stage);
        $this->assertNull($replacement->driver_id);
        $this->assertSame($original->order_id, $replacement->order_id);

        $audit = AuditLog::where('action', 'delivery.reassigned')->sole();
        $this->assertSame('Driver broke down', $audit->reason);
        $this->assertSame($this->driver->id, $audit->before['driver_id']);
    }

    #[Test]
    public function the_removed_driver_is_not_offered_the_replacement(): void
    {
        $admin = User::factory()->admin()->create();
        $other = Driver::factory()->readyInGombe()->create();
        $this->driver->forceFill(['idle_since' => now()->subHour()])->save();

        $replacement = $this->stages->reassign($this->delivery, $admin, 'Driver unreachable');
        $offer = app(DispatchService::class)->redispatch($replacement->fresh());

        $this->assertNotNull($offer);
        $this->assertSame($other->id, $offer->driver_id);
        $this->assertSame(0, $replacement->offers()->where('driver_id', $this->driver->id)->count());
    }

    #[Test]
    public function a_delivery_cannot_be_reassigned_once_the_food_is_collected(): void
    {
        $admin = User::factory()->admin()->create();
        foreach ([DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant, DeliveryStage::PickedUp] as $stage) {
            $this->delivery = $this->stages->advance($this->delivery, $stage, $this->driver);
        }

        // Audit NF-035: a new driver would be sent for food already in the
        // first driver's bag.
        try {
            $this->stages->reassign($this->delivery, $admin, 'Driver slow');
            $this->fail('Reassigning after pickup should be refused.');
        } catch (DomainException $e) {
            $this->assertArrayHasKey('hint', $e->details);
        }

        $this->assertSame(DeliveryStage::PickedUp, $this->delivery->fresh()->stage);
        $this->assertSame(1, Delivery::count());
    }

    #[Test]
    public function suspending_a_driver_before_pickup_hands_their_delivery_to_someone_else(): void
    {
        $admin = User::factory()->admin()->create();

        app(KycService::class)
            ->decide($this->driver, KycStatus::Suspended, $admin, 'Documents forged');

        // Audit NF-040: the delivery does not stay with them.
        $this->assertSame(DeliveryStage::Reassigned, $this->delivery->fresh()->stage);
        $this->assertSame(1, Delivery::where('stage', DeliveryStage::OfferPending->value)->count());
    }

    #[Test]
    public function suspending_a_driver_who_is_carrying_food_is_flagged(): void
    {
        $admin = User::factory()->admin()->create();
        foreach ([DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant, DeliveryStage::PickedUp] as $stage) {
            $this->delivery = $this->stages->advance($this->delivery, $stage, $this->driver);
        }

        app(KycService::class)
            ->decide($this->driver, KycStatus::Suspended, $admin, 'Complaint');

        $this->assertSame(DeliveryStage::PickedUp, $this->delivery->fresh()->stage);
        $this->assertSame(1, AuditLog::where('action', 'driver.suspended_with_food')->count());
    }

    #[Test]
    public function reassigning_without_a_reason_is_refused(): void
    {
        $admin = User::factory()->admin()->create();

        $this->expectException(DomainException::class);
        $this->stages->reassign($this->delivery, $admin, '  ');
    }

    #[Test]
    public function a_terminal_delivery_cannot_be_cancelled_again(): void
    {
        $admin = User::factory()->admin()->create();
        $this->stages->cancel($this->delivery, $admin, 'First cancellation');

        $this->expectException(DomainException::class);
        $this->stages->cancel($this->delivery->fresh(), $admin, 'Second cancellation');
    }

    #[Test]
    public function the_stage_history_cannot_be_rewritten(): void
    {
        $event = $this->delivery->events()->first();

        $this->expectException(\LogicException::class);
        $event->update(['to_stage' => 'delivered']);
    }
}
