<?php

declare(strict_types=1);

namespace Tests\Feature\Handover;

use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Handover\HandoverService;
use App\Application\Payments\PaymentService;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Deliveries\DriverCash;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Resources\DriverDeliveryResource;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\HandoverAttempt;
use App\Models\HandoverCode;
use App\Models\Order;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Server-side handover verification.
 *
 * This is the replacement for the old on-device check, where the Driver app
 * compared what the customer said against a constant compiled into the binary
 * (`_demoHandoverCode = '4821'`). Anyone who could read the app could complete
 * any delivery. These tests exist to keep that from coming back.
 */
final class HandoverVerificationTest extends TestCase
{
    use RefreshDatabase;

    private HandoverService $handover;

    private Driver $driver;

    private Delivery $delivery;

    private string $code;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->handover = app(HandoverService::class);

        $branch = Branch::factory()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $branch->id]);
        $this->driver = Driver::factory()->readyInGombe()->create();

        $delivery = app(DispatchService::class)->dispatch($order);
        $delivery = app(OfferAcceptance::class)->accept($delivery->offers()->sole(), $this->driver);

        $stages = app(DeliveryStateMachine::class);
        foreach ([
            DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant, DeliveryStage::PickedUp,
            DeliveryStage::ToCustomer, DeliveryStage::Arrived,
        ] as $stage) {
            $delivery = $stages->advance($delivery, $stage, $this->driver);
        }

        $this->delivery = $delivery;
        $this->code = $this->handover->issue($delivery);
    }

    #[Test]
    public function the_stored_code_is_a_hash_and_not_the_code(): void
    {
        $record = HandoverCode::where('delivery_id', $this->delivery->id)->sole();

        $this->assertNotSame($this->code, $record->code_hash);
        $this->assertStringNotContainsString($this->code, $record->code_hash);

        // Argon2id, and it verifies - so this is a real password hash rather
        // than an encoding someone could reverse.
        $this->assertTrue(password_verify($this->code, $record->code_hash));
        $this->assertSame('argon2id', $record->algo);
    }

    #[Test]
    public function the_code_never_appears_in_any_driver_facing_payload(): void
    {
        $record = HandoverCode::where('delivery_id', $this->delivery->id)->sole();

        // Hidden from serialisation, so it cannot leak through an API resource
        // that happens to include the relation.
        $this->assertArrayNotHasKey('code_hash', $record->toArray());

        $delivery = $this->delivery->fresh()->load('handoverCode');
        $this->assertStringNotContainsString($this->code, json_encode($delivery->toArray()));
    }

    #[Test]
    public function a_correct_code_completes_the_delivery(): void
    {
        $completed = $this->handover->verify($this->delivery, $this->driver, $this->code);

        $this->assertSame(DeliveryStage::Delivered, $completed->stage);
        $this->assertNotNull($completed->delivered_at);
        $this->assertNotNull(HandoverCode::where('delivery_id', $this->delivery->id)->sole()->verified_at);

        // It passes through Handover on the way, so the history reads properly.
        $stages = $completed->events()->pluck('to_stage')->all();
        $this->assertContains('handover', $stages);
        $this->assertContains('delivered', $stages);
    }

    #[Test]
    public function cash_collected_at_the_door_is_recorded_against_the_driver(): void
    {
        // Audit G-109: an unpaid order is cash on delivery.
        $this->handover->verify($this->delivery, $this->driver, $this->code);

        $order = $this->delivery->order->fresh();
        $this->assertSame($order->total_centimes, $order->cash_collected_centimes);
        $this->assertSame($this->driver->id, $order->cash_collected_by_driver_id);
        $this->assertNotNull($order->cash_collected_at);
    }

    #[Test]
    public function the_driver_is_told_how_much_cash_to_collect(): void
    {
        $data = DriverDeliveryResource::make($this->delivery->fresh());

        $this->assertSame((int) $this->delivery->order->total_centimes, $data['order']['cash_to_collect_centimes']);
    }

    #[Test]
    public function review_f4_cash_taken_at_the_door_is_added_to_what_the_driver_holds(): void
    {
        $this->handover->verify($this->delivery, $this->driver, $this->code);
        // A retried completion does not count it twice.
        $this->handover->verify($this->delivery, $this->driver, $this->code);

        $this->assertSame(
            [(string) ($this->delivery->order->currency ?? 'CDF') => (int) $this->delivery->order->total_centimes],
            app(DriverCash::class)->heldBy($this->driver->id),
        );
    }

    /** A mobile-money attempt on this cash order, as older app versions could start. */
    private function onlineAttempt(PaymentStatus $status): void
    {
        $order = $this->delivery->order;
        Payment::create([
            'order_id' => $order->id, 'customer_id' => $order->customer_id, 'provider' => 'simulated',
            'method' => 'mpesa', 'payer_last4' => '1234', 'amount_centimes' => $order->total_centimes,
            'currency' => 'CDF', 'status' => $status,
        ]);
    }

    #[Test]
    public function review_f2_a_pending_online_attempt_still_leaves_the_cash_to_collect(): void
    {
        $this->onlineAttempt(PaymentStatus::Processing);

        $data = DriverDeliveryResource::make($this->delivery->fresh());

        $this->assertSame((int) $this->delivery->order->total_centimes, $data['order']['cash_to_collect_centimes']);
    }

    #[Test]
    public function review_f2_handover_records_the_cash_when_the_online_payment_did_not_succeed(): void
    {
        $this->onlineAttempt(PaymentStatus::Processing);

        $this->handover->verify($this->delivery, $this->driver, $this->code);

        $order = $this->delivery->order->fresh();
        $this->assertSame((int) $order->total_centimes, $order->cash_collected_centimes);
        $this->assertSame($this->driver->id, $order->cash_collected_by_driver_id);
    }

    #[Test]
    public function review_f2_a_cash_order_cannot_be_switched_to_an_online_payment(): void
    {
        $order = $this->delivery->order;

        try {
            app(PaymentService::class)->start($order, $order->customer, PaymentMethod::Mpesa, '0890001234');
            $this->fail('A cash order must not start an online payment.');
        } catch (DomainException $e) {
            $this->assertSame(ErrorCode::PaymentNotPossible, $e->errorCode);
            $this->assertSame('cash_order', $e->details['hint']);
        }

        $this->assertSame(0, Payment::count());
    }

    #[Test]
    public function review_f2_a_succeeded_online_payment_leaves_nothing_to_collect(): void
    {
        // An older order paid online before the way to pay was recorded.
        $this->onlineAttempt(PaymentStatus::Succeeded);

        $this->assertSame(0, DriverDeliveryResource::make($this->delivery->fresh())['order']['cash_to_collect_centimes']);

        $this->handover->verify($this->delivery, $this->driver, $this->code);
        $this->assertNull($this->delivery->order->fresh()->cash_collected_centimes);
    }

    #[Test]
    public function a_wrong_code_does_not_complete_the_delivery(): void
    {
        $wrong = $this->code === '0000' ? '1111' : '0000';

        try {
            $this->handover->verify($this->delivery, $this->driver, $wrong);
            $this->fail('A wrong code must not complete a delivery.');
        } catch (DomainException $e) {
            $this->assertSame('HANDOVER_CODE_INVALID', $e->errorCode->value);
            $this->assertSame(4, $e->details['attempts_remaining']);
        }

        $this->assertSame(DeliveryStage::Arrived, $this->delivery->fresh()->stage);
        $this->assertSame(0, DriverEarning::count());
    }

    #[Test]
    public function attempts_are_limited_and_then_locked(): void
    {
        $wrong = $this->code === '0000' ? '1111' : '0000';
        $max = (int) config('handover.max_attempts');

        for ($i = 1; $i < $max; $i++) {
            try {
                $this->handover->verify($this->delivery->fresh(), $this->driver, $wrong);
            } catch (DomainException $e) {
                $this->assertSame('HANDOVER_CODE_INVALID', $e->errorCode->value);
                $this->assertSame($max - $i, $e->details['attempts_remaining']);
            }
        }

        try {
            $this->handover->verify($this->delivery->fresh(), $this->driver, $wrong);
            $this->fail('The delivery should have locked.');
        } catch (DomainException $e) {
            $this->assertSame('HANDOVER_LOCKED', $e->errorCode->value);
        }

        // Even the right code is refused once locked - otherwise the limit is
        // only a speed bump for someone guessing.
        try {
            $this->handover->verify($this->delivery->fresh(), $this->driver, $this->code);
            $this->fail('A locked delivery must refuse even the correct code.');
        } catch (DomainException $e) {
            $this->assertSame('HANDOVER_LOCKED', $e->errorCode->value);
        }

        $this->assertSame(DeliveryStage::Arrived, $this->delivery->fresh()->stage);
    }

    private function lockByGuessing(): void
    {
        $wrong = $this->code === '0000' ? '1111' : '0000';

        for ($i = 0; $i < (int) config('handover.max_attempts'); $i++) {
            try {
                $this->handover->verify($this->delivery->fresh(), $this->driver, $wrong);
            } catch (DomainException) {
            }
        }
    }

    #[Test]
    public function asking_for_a_new_code_does_not_reset_the_guess_limit(): void
    {
        $this->lockByGuessing();

        $fresh = $this->handover->issue($this->delivery->fresh());

        try {
            $this->handover->verify($this->delivery->fresh(), $this->driver, $fresh);
            $this->fail('A new code must not lift the lock.');
        } catch (DomainException $e) {
            $this->assertSame('HANDOVER_LOCKED', $e->errorCode->value);
        }
    }

    #[Test]
    public function an_administrator_can_lift_the_lock_with_a_reason_and_it_is_audited(): void
    {
        $this->lockByGuessing();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/deliveries/{$this->delivery->public_id}/handover/unlock", ['reason' => 'Customer confirmed by phone'])
            ->assertOk();

        $this->assertSame(1, AuditLog::where('action', 'delivery.handover_unlocked')->count());

        $this->handover->verify($this->delivery->fresh(), $this->driver, $this->code);
        $this->assertSame(DeliveryStage::Delivered, $this->delivery->fresh()->stage);
    }

    #[Test]
    public function locking_is_audited_so_an_operator_can_see_it(): void
    {
        $wrong = $this->code === '0000' ? '1111' : '0000';

        for ($i = 0; $i < (int) config('handover.max_attempts'); $i++) {
            try {
                $this->handover->verify($this->delivery->fresh(), $this->driver, $wrong);
            } catch (DomainException) {
                // expected
            }
        }

        // Either a driver at the wrong door or someone trying codes. Both are
        // things an operator needs to see.
        $this->assertSame(1, AuditLog::where('action', 'handover.locked')->count());
    }

    #[Test]
    public function attempts_are_recorded_without_the_submitted_value(): void
    {
        $wrong = $this->code === '0000' ? '1111' : '0000';

        try {
            $this->handover->verify($this->delivery, $this->driver, $wrong);
        } catch (DomainException) {
            // expected
        }

        $attempt = HandoverAttempt::where('delivery_id', $this->delivery->id)->sole();

        $this->assertSame('invalid', $attempt->result);
        $this->assertNotNull($attempt->attempted_at);

        /*
         * The outcome is recorded; the digits are not. Storing what someone
         * typed would recreate the leak the hashing removes, and a near-miss
         * is still most of a four-digit secret.
         *
         * Checked field by field rather than against the serialised row: a
         * four-digit string turns up inside timestamps often enough that a
         * whole-blob search reports failures that are not real.
         */
        $stored = collect($attempt->getAttributes())
            ->except(['attempted_at', 'created_at', 'updated_at'])
            ->map(fn ($v): string => (string) $v);

        foreach ($stored as $column => $value) {
            $this->assertStringNotContainsString($wrong, $value, "Submitted code leaked into {$column}");
            $this->assertStringNotContainsString($this->code, $value, "Real code leaked into {$column}");
        }

        // And there is no column for it to have been written to in the first
        // place, which is the stronger guarantee.
        $this->assertArrayNotHasKey('code', $attempt->getAttributes());
        $this->assertArrayNotHasKey('submitted_code', $attempt->getAttributes());
    }

    #[Test]
    public function neither_the_code_nor_the_attempt_is_written_to_the_log(): void
    {
        $captured = [];
        Log::listen(function ($message) use (&$captured): void {
            $captured[] = $message->message.' '.json_encode($message->context);
        });

        $this->handover->issue($this->delivery->fresh());
        $fresh = $this->handover->issue($this->delivery->fresh());

        try {
            $this->handover->verify($this->delivery->fresh(), $this->driver, '9999');
        } catch (DomainException) {
            // expected
        }

        $completed = $this->handover->verify($this->delivery->fresh(), $this->driver, $fresh);

        // The flow really ran, so the log check below is examining the right
        // thing rather than passing because nothing happened.
        $this->assertSame(DeliveryStage::Delivered, $completed->stage);

        foreach ($captured as $line) {
            $this->assertStringNotContainsString($fresh, $line, 'A handover code reached the log.');
        }

        $this->assertSame(
            0,
            collect($captured)->filter(fn (string $l): bool => str_contains($l, $fresh))->count(),
            'A handover code reached the log.'
        );
    }

    #[Test]
    public function completion_creates_earnings_exactly_once(): void
    {
        $this->handover->verify($this->delivery, $this->driver, $this->code);

        // Five retries of a request whose response was lost.
        for ($i = 0; $i < 5; $i++) {
            $this->handover->verify($this->delivery->fresh(), $this->driver, $this->code);
        }

        $earnings = DriverEarning::where('delivery_id', $this->delivery->id)->get();

        $this->assertCount(1, $earnings);
        $this->assertSame($this->delivery->payout_centimes, $earnings->first()->amount_centimes);
        $this->assertSame($this->driver->id, $earnings->first()->driver_id);
    }

    #[Test]
    public function a_delivery_that_has_not_reached_the_customer_cannot_be_handed_over(): void
    {
        $branch = Branch::factory()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $branch->id]);
        $driver = Driver::factory()->readyInGombe()->create();

        $delivery = app(DispatchService::class)->dispatch($order);
        $delivery = app(OfferAcceptance::class)->accept($delivery->offers()->sole(), $driver);

        $code = $this->handover->issue($delivery);

        // Still at the restaurant. A code that worked here would let a driver
        // close out an order they have not delivered.
        $this->expectException(DomainException::class);
        $this->handover->verify($delivery, $driver, $code);
    }

    #[Test]
    public function another_driver_cannot_verify_this_delivery(): void
    {
        $other = Driver::factory()->readyInGombe()->create();

        try {
            $this->handover->verify($this->delivery, $other, $this->code);
            $this->fail('Only the assigned driver may verify.');
        } catch (DomainException $e) {
            $this->assertSame('NOT_FOUND', $e->errorCode->value);
        }
    }

    #[Test]
    public function an_expired_code_is_refused(): void
    {
        HandoverCode::where('delivery_id', $this->delivery->id)
            ->update(['expires_at' => now()->subMinute()]);

        try {
            $this->handover->verify($this->delivery, $this->driver, $this->code);
            $this->fail('An expired code must not work.');
        } catch (DomainException $e) {
            $this->assertSame('HANDOVER_CODE_INVALID', $e->errorCode->value);
        }

        $this->assertSame('expired', HandoverAttempt::latest('id')->first()->result);
    }

    #[Test]
    public function reissuing_replaces_the_previous_code(): void
    {
        $original = $this->code;
        $replacement = $this->handover->issue($this->delivery);

        try {
            $this->handover->verify($this->delivery, $this->driver, $original);
            $this->fail('The superseded code must stop working.');
        } catch (DomainException $e) {
            $this->assertSame('HANDOVER_CODE_INVALID', $e->errorCode->value);
        }

        $this->assertSame(
            DeliveryStage::Delivered,
            $this->handover->verify($this->delivery->fresh(), $this->driver, $replacement)->stage
        );
    }

    #[Test]
    public function issued_codes_are_not_predictable(): void
    {
        $codes = collect(range(1, 60))->map(fn (): string => $this->handover->issue($this->delivery->fresh()));

        // A credential generated with rand() would be no better than the
        // constant it replaced. This is a smoke check, not a statistical
        // proof: a fixed or trivially cycling generator would not survive it.
        $this->assertGreaterThan(20, $codes->unique()->count());
        $this->assertSame(
            (int) config('handover.code_length'),
            strlen($codes->first())
        );
    }
}
