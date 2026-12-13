<?php

declare(strict_types=1);

namespace Tests\Feature\Handover;

use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Handover\HandoverService;
use App\Domain\Deliveries\DeliveryStage;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\HandoverAttempt;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staging report D2, tried the way the driver app does it: over the API,
 * each try with its own Idempotency-Key.
 *
 * One wrong code made the app's counter fall from 5 to 0, yet the right code
 * was accepted straight after. The driver had typed a code before the
 * customer opened theirs: the server answered "0 tries left" without
 * counting anything. Now that answer keeps every try and says what to ask
 * for; once a code exists, each wrong one costs exactly one try, and after
 * the limit even the right code is refused until an administrator unlocks.
 */
final class HandoverAttemptsOverHttpTest extends TestCase
{
    use RefreshDatabase;

    private Driver $driver;

    private Delivery $delivery;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();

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
    }

    /** @param  array<string, mixed>  $extra */
    private function submit(string $code, array $extra = []): TestResponse
    {
        return $this->actingAs($this->driver->user)->postJson(
            "/api/v1/driver/delivery/{$this->delivery->public_id}/handover",
            ['code' => $code] + $extra,
            ['Idempotency-Key' => (string) Str::uuid()],
        );
    }

    private function attemptsShownToDriver(): int
    {
        return (int) $this->actingAs($this->driver->user)
            ->getJson('/api/v1/driver/delivery/current')
            ->json('data.delivery.handover.attempts_remaining');
    }

    #[Test]
    public function a_code_typed_before_the_customer_opened_theirs_costs_nothing_and_says_so(): void
    {
        $this->submit('1234')
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'HANDOVER_CODE_INVALID')
            ->assertJsonPath('error.details.attempts_remaining', 5)
            ->assertJsonPath('error.details.hint', 'code_not_shown_yet');

        $this->assertSame(0, HandoverAttempt::count());
    }

    #[Test]
    public function each_wrong_code_costs_one_try_and_the_limit_really_locks(): void
    {
        $code = app(HandoverService::class)->issue($this->delivery);
        $wrong = $code === '0000' ? '1111' : '0000';

        foreach ([4, 3, 2, 1] as $left) {
            $this->submit($wrong)
                ->assertStatus(422)
                ->assertJsonPath('error.code', 'HANDOVER_CODE_INVALID')
                ->assertJsonPath('error.details.attempts_remaining', $left);
            $this->assertSame($left, $this->attemptsShownToDriver());
        }

        $this->submit($wrong)->assertStatus(423)->assertJsonPath('error.code', 'HANDOVER_LOCKED');

        // The right code is refused once locked: the limit is not a speed bump.
        $this->submit($code)->assertStatus(423)->assertJsonPath('error.code', 'HANDOVER_LOCKED');
        $this->assertSame(DeliveryStage::Arrived, $this->delivery->fresh()->stage);
        $this->assertTrue((bool) $this->actingAs($this->driver->user)
            ->getJson('/api/v1/driver/delivery/current')->json('data.delivery.handover.locked'));

        // Support unlocks; then the right code goes through.
        $admin = User::factory()->admin()->create();
        $this->actingAs($admin)
            ->postJson("/api/v1/admin/deliveries/{$this->delivery->public_id}/handover/unlock", ['reason' => 'Driver called, customer confirmed'])
            ->assertOk();

        $this->submit($code)->assertOk()->assertJsonPath('data.delivery.stage', 'delivered');
    }

    #[Test]
    public function the_cash_the_driver_confirms_must_match_and_a_slip_costs_no_try(): void
    {
        // Report D3: the driver confirms "Collected X FC" before the code.
        $code = app(HandoverService::class)->issue($this->delivery);
        $due = HandoverService::cashDue($this->delivery->order->fresh());
        $this->assertGreaterThan(0, $due);

        $this->submit($code, ['cash_collected_centimes' => $due - 100])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonPath('error.details.cash_due_centimes', $due);
        $this->assertSame(5, $this->attemptsShownToDriver());

        $this->submit($code, ['cash_collected_centimes' => $due])
            ->assertOk()
            ->assertJsonPath('data.delivery.stage', 'delivered');
        $this->assertSame($due, (int) $this->delivery->order->fresh()->cash_collected_centimes);
    }
}
