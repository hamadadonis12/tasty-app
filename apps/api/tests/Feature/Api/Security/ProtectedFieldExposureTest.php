<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Security;

use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Handover\HandoverService;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Providers\H3Index;
use App\Domain\Providers\PhoneMasker;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverDocument;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Nothing protected may reach a response or a log.
 *
 * These sweep whole response bodies rather than checking named fields,
 * because the failure being guarded against is a field nobody thought about -
 * a relation eager-loaded for convenience, a model serialised whole, a column
 * added months later. A test that only looks where the secret is supposed to
 * be would not catch any of those.
 */
final class ProtectedFieldExposureTest extends TestCase
{
    use RefreshDatabase;

    private Driver $driver;

    private Delivery $delivery;

    private string $handoverCode;

    private Order $order;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();

        $branch = Branch::factory()->create();
        $this->order = Order::factory()->ready()->create(['branch_id' => $branch->id]);
        $this->driver = Driver::factory()->readyInGombe()->create();

        DriverDocument::create([
            'driver_id' => $this->driver->id,
            'type' => 'id_card',
            'file_path' => 'kyc/secret-identity-document-98765.jpg',
            'status' => 'approved',
        ]);

        $delivery = app(DispatchService::class)->dispatch($this->order);
        $this->delivery = app(OfferAcceptance::class)->accept($delivery->offers()->sole(), $this->driver);

        $stages = app(DeliveryStateMachine::class);
        foreach ([
            DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant, DeliveryStage::PickedUp,
            DeliveryStage::ToCustomer, DeliveryStage::Arrived,
        ] as $stage) {
            $this->delivery = $stages->advance($this->delivery, $stage, $this->driver);
        }

        $this->handoverCode = app(HandoverService::class)->issue($this->delivery);
    }

    /**
     * Every driver-reachable GET, as raw text.
     *
     * @return array<string, string>
     */
    private function driverResponseBodies(): array
    {
        $this->actingAs($this->driver->user);

        $bodies = [];

        foreach ([
            '/api/v1/auth/me',
            '/api/v1/driver/profile',
            '/api/v1/driver/offers',
            '/api/v1/driver/delivery/current',
            '/api/v1/driver/earnings',
            '/api/v1/driver/deliveries',
        ] as $path) {
            $bodies[$path] = $this->getJson($path)->getContent();
        }

        return $bodies;
    }

    #[Test]
    public function the_handover_code_never_appears_in_any_driver_response(): void
    {
        foreach ($this->driverResponseBodies() as $path => $body) {
            $this->assertStringNotContainsString(
                $this->handoverCode,
                $body,
                "The handover code appeared in {$path}"
            );
        }
    }

    #[Test]
    public function the_handover_hash_never_appears_in_any_driver_response(): void
    {
        $hash = $this->delivery->handoverCode->code_hash;

        foreach ($this->driverResponseBodies() as $path => $body) {
            $this->assertStringNotContainsString($hash, $body, "The handover hash appeared in {$path}");

            // The Argon2id prefix, in case a partial or re-encoded hash slips
            // through some other serialisation.
            $this->assertStringNotContainsString('$argon2', $body, "An Argon2 hash appeared in {$path}");
            $this->assertStringNotContainsString('code_hash', $body, "code_hash appeared in {$path}");
        }
    }

    #[Test]
    public function the_handover_response_exposes_only_the_outcome(): void
    {
        $response = $this->actingAs($this->driver->user)->postJson(
            "/api/v1/driver/delivery/{$this->delivery->public_id}/handover",
            ['code' => $this->handoverCode],
        )->assertOk();

        $body = $response->getContent();

        $this->assertStringNotContainsString($this->handoverCode, $body);
        $this->assertStringNotContainsString('$argon2', $body);
        $response->assertJsonPath('data.delivery.stage', 'delivered');
    }

    #[Test]
    public function a_failed_handover_response_does_not_echo_the_submitted_code(): void
    {
        $wrong = '135791';

        $response = $this->actingAs($this->driver->user)->postJson(
            "/api/v1/driver/delivery/{$this->delivery->public_id}/handover",
            ['code' => $wrong],
        )->assertStatus(422);

        // Validation errors habitually echo the input back. This one must not.
        $this->assertStringNotContainsString($wrong, $response->getContent());
        $this->assertStringNotContainsString($this->handoverCode, $response->getContent());
        $response->assertJsonPath('error.details.attempts_remaining', 4);
    }

    #[Test]
    public function handover_activity_never_reaches_the_log(): void
    {
        $lines = [];
        Log::listen(function ($message) use (&$lines): void {
            $lines[] = $message->message.' '.json_encode($message->context);
        });

        $this->actingAs($this->driver->user);
        $this->postJson("/api/v1/driver/delivery/{$this->delivery->public_id}/handover", ['code' => '999999']);
        $this->postJson("/api/v1/driver/delivery/{$this->delivery->public_id}/handover", ['code' => $this->handoverCode]);

        foreach ($lines as $line) {
            $this->assertStringNotContainsString($this->handoverCode, $line);
            $this->assertStringNotContainsString('999999', $line);
            $this->assertStringNotContainsString('$argon2', $line);
        }
    }

    #[Test]
    public function driver_identity_documents_never_appear_in_a_driver_response(): void
    {
        foreach ($this->driverResponseBodies() as $path => $body) {
            $this->assertStringNotContainsString('secret-identity-document', $body, "A document path appeared in {$path}");
            $this->assertStringNotContainsString('driver_documents', $body);
        }
    }

    #[Test]
    public function the_customers_own_phone_number_never_reaches_the_driver(): void
    {
        $this->order->customer->forceFill(['phone' => '+243811234567'])->save();

        foreach ($this->driverResponseBodies() as $path => $body) {
            $this->assertStringNotContainsString('811234567', $body, "The customer's number appeared in {$path}");
        }

        $dropoff = $this->getJson('/api/v1/driver/delivery/current')->json('data.delivery.dropoff');
        $this->assertNull($dropoff['phone']);
        $this->assertSame(['available' => false, 'reason' => 'masking_not_configured'], $dropoff['call']);
    }

    #[Test]
    public function with_a_masking_provider_the_driver_gets_a_proxy_number(): void
    {
        $this->app->instance(PhoneMasker::class, new class implements PhoneMasker
        {
            public function maskedNumberFor(string $callerReference, string $recipientReference): array
            {
                return ['number' => '+243900000999', 'expires_at' => null, 'simulated' => false, 'configured' => true];
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function name(): string
            {
                return 'proxy';
            }
        });

        $this->actingAs($this->driver->user);
        $dropoff = $this->getJson('/api/v1/driver/delivery/current')->json('data.delivery.dropoff');

        $this->assertSame('+243900000999', $dropoff['phone']);
        $this->assertTrue($dropoff['call']['available']);
    }

    #[Test]
    public function password_hashes_and_tokens_never_appear_in_a_response(): void
    {
        foreach ($this->driverResponseBodies() as $path => $body) {
            $this->assertStringNotContainsString('password', $body, "A password field appeared in {$path}");
            $this->assertStringNotContainsString('$2y$', $body, "A bcrypt hash appeared in {$path}");
            $this->assertStringNotContainsString('remember_token', $body);
        }
    }

    #[Test]
    public function internal_row_ids_are_not_used_as_public_identifiers(): void
    {
        $this->actingAs($this->driver->user);

        $profile = $this->getJson('/api/v1/driver/profile')->json('data');
        $current = $this->getJson('/api/v1/driver/delivery/current')->json('data.delivery');

        foreach ([$profile['id'], $current['id']] as $identifier) {
            // A uuid, not a sequential integer - so a caller cannot walk the
            // space by adding one.
            $this->assertMatchesRegularExpression(
                '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
                $identifier
            );
        }
    }

    #[Test]
    public function another_drivers_details_never_appear_in_this_drivers_responses(): void
    {
        $stranger = Driver::factory()->readyInGombe()->create();
        $stranger->user->forceFill(['name' => 'Someone Else Entirely'])->save();

        foreach ($this->driverResponseBodies() as $path => $body) {
            $this->assertStringNotContainsString('Someone Else Entirely', $body, "Another driver leaked into {$path}");
            $this->assertStringNotContainsString($stranger->public_id, $body);
        }
    }

    #[Test]
    public function an_internal_failure_does_not_expose_its_details(): void
    {
        // A route that will fail inside the framework rather than in a handler
        // we wrote, which is where internal text usually escapes.
        $response = $this->actingAs($this->driver->user)
            ->postJson('/api/v1/driver/delivery/not-a-real-uuid/advance', ['to_stage' => 'toRestaurant']);

        $body = $response->getContent();

        foreach (['SQLSTATE', 'vendor/laravel', '.php', 'Stack trace', 'App\\\\Models'] as $internal) {
            $this->assertStringNotContainsString($internal, $body, "Internal detail [{$internal}] reached the client");
        }

        $response->assertJsonStructure(['error' => ['code', 'message', 'details', 'request_id']]);
    }

    #[Test]
    public function mass_assignment_cannot_move_protected_columns(): void
    {
        $this->actingAs($this->driver->user);

        $before = $this->driver->fresh();

        // Every one of these is a field the client has no business setting.
        $this->postJson('/api/v1/driver/location', [
            'lat' => -4.3167,
            'lng' => 15.3000,
            'driver_id' => 99999,
            'kyc_status' => 'approved',
            'managed_by' => 'partner_fleet',
            'availability' => 'online',
            // Limete's cell, eleven rings from the coordinates actually sent.
            'h3_cell' => '88838ea8e7fffff',
            'id' => 1,
            'public_id' => '00000000-0000-0000-0000-000000000000',
        ])->assertOk();

        $after = $this->driver->fresh();

        $this->assertSame($before->public_id, $after->public_id);
        $this->assertSame($before->kyc_status, $after->kyc_status);
        $this->assertSame($before->managed_by, $after->managed_by);
        $this->assertSame($this->driver->id, $after->currentLocation->driver_id);

        // The stored cell is derived from the coordinates in the body, not
        // taken from the cell in the body - so a driver cannot sit in Limete
        // and claim to be outside a Gombe restaurant.
        $this->assertNotSame('88838ea8e7fffff', $after->currentLocation->h3_cell);
        $this->assertSame(
            app(H3Index::class)
                ->latLngToCell(-4.3167, 15.3000, (int) config('dispatch.h3.resolution')),
            $after->currentLocation->h3_cell,
        );
    }

    #[Test]
    public function a_driver_cannot_promote_themselves_through_the_availability_endpoint(): void
    {
        $pending = Driver::factory()->online()->withVehicle()->at(-4.3167, 15.3000)->create();

        $this->actingAs($pending->user)->postJson('/api/v1/driver/availability', [
            'online' => true,
            'kyc_status' => 'approved',
        ])->assertStatus(403);

        $this->assertSame('pending', $pending->fresh()->kyc_status->value);
    }

    #[Test]
    public function a_driver_cannot_reach_the_owner_or_admin_surfaces(): void
    {
        $this->actingAs($this->driver->user);

        // Present but empty rather than erroring: the scoping query simply
        // finds nothing belonging to them.
        $this->getJson('/api/v1/owner/restaurants')->assertOk()->assertJsonCount(0, 'data');

        $branch = $this->order->branch;
        $this->getJson("/api/v1/owner/branches/{$branch->public_id}")->assertStatus(404);
    }

    #[Test]
    public function an_owner_cannot_read_a_drivers_delivery_through_the_driver_api(): void
    {
        $owner = User::factory()->owner()->create();

        $this->actingAs($owner)
            ->getJson('/api/v1/driver/delivery/current')
            ->assertStatus(403);

        $this->actingAs($owner)
            ->postJson("/api/v1/driver/delivery/{$this->delivery->public_id}/handover", ['code' => $this->handoverCode])
            ->assertStatus(403);

        $this->assertSame(DeliveryStage::Arrived, $this->delivery->fresh()->stage);
    }
}
