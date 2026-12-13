<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Handover\HandoverService;
use App\Domain\Accounts\Permission;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Promotions\PromotionPlacement;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverDocument;
use App\Models\Order;
use App\Models\Promotion;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class AdminEndpointTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Restaurant $burgerLab;

    private Branch $gombe;

    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-09-21 09:00:00', 'UTC'));

        $this->admin = User::factory()->admin()->create();
        $this->burgerLab = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->gombe = Branch::factory()->create(['restaurant_id' => $this->burgerLab->id, 'name' => 'Gombe']);

        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create(['branch_id' => $this->gombe->id]);
        }

        $this->driver = Driver::factory()->readyInGombe()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function asAdmin(): self
    {
        $this->actingAs($this->admin);

        return $this;
    }

    /**
     * A delivery already accepted by a driver.
     *
     * Takes the driver explicitly because one driver may only hold one active
     * delivery - a test wanting two has to supply two, or dispatch correctly
     * finds nobody for the second.
     */
    private function assignedDelivery(?Driver $driver = null): Delivery
    {
        $driver ??= $this->driver;
        $order = Order::factory()->ready()->create(['branch_id' => $this->gombe->id]);
        $delivery = app(DispatchService::class)->dispatch($order);

        return app(OfferAcceptance::class)->accept(
            $delivery->offers()->where('driver_id', $driver->id)->sole(),
            $driver,
        );
    }

    // --- Access -------------------------------------------------------------

    #[Test]
    public function the_admin_surface_is_closed_to_everyone_else(): void
    {
        $owner = User::factory()->owner()->create();
        $driverUser = $this->driver->user;

        foreach ([$owner, $driverUser] as $outsider) {
            foreach ([
                '/api/v1/admin/dashboard',
                '/api/v1/admin/drivers',
                '/api/v1/admin/deliveries',
                '/api/v1/admin/promotions',
                '/api/v1/admin/audit-logs',
            ] as $path) {
                $this->actingAs($outsider)->getJson($path)
                    ->assertStatus(403, "{$path} should be closed to a non-administrator");
            }
        }
    }

    #[Test]
    public function a_suspended_administrator_loses_access_immediately(): void
    {
        $token = $this->admin->createToken('console')->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/admin/dashboard')->assertOk();

        $this->admin->suspend('Offboarded');
        $this->forgetAuthenticatedUser();

        $this->withToken($token)->getJson('/api/v1/admin/dashboard')->assertStatus(401);
    }

    // --- Drivers and KYC ----------------------------------------------------

    #[Test]
    public function the_roster_reports_online_state_and_location_freshness(): void
    {
        $response = $this->asAdmin()->getJson('/api/v1/admin/drivers')->assertOk();
        $row = collect($response->json('data'))->firstWhere('id', $this->driver->public_id);

        $this->assertTrue($row['is_online']);
        $this->assertTrue($row['location']['is_fresh']);
        // The operational cell, which is what dispatch decisions are made on -
        // not a second-by-second trail of someone's movements.
        $this->assertSame($this->driver->currentLocation->h3_cell, $row['location']['h3_cell']);
        $this->assertIsInt($row['location']['seconds_since_fix']);
    }

    #[Test]
    public function seeing_the_roster_does_not_grant_sight_of_identity_documents(): void
    {
        DriverDocument::create([
            'driver_id' => $this->driver->id,
            'type' => 'id_card',
            'file_path' => 'kyc/private-document-12345.jpg',
            'status' => 'pending',
        ]);

        /*
         * A dispatcher: the roster and the live board, nothing more.
         *
         * Granted directly rather than through the administrator role, which
         * by design holds everything. This is why the admin routes are gated
         * on permissions rather than on the role - a role gate could not
         * express an account this narrow.
         */
        $dispatcher = User::factory()->create();
        $dispatcher->givePermissionTo(Permission::AdminDriverView->value);

        $response = $this->actingAs($dispatcher)
            ->getJson("/api/v1/admin/drivers/{$this->driver->public_id}")->assertOk();

        $this->assertArrayNotHasKey('documents', $response->json('data'));
        $this->assertStringNotContainsString('private-document', $response->getContent());

        // A reviewer sees that documents exist - but the references, not the
        // files themselves.
        $reviewed = $this->asAdmin()
            ->getJson("/api/v1/admin/drivers/{$this->driver->public_id}")->assertOk();

        $this->assertCount(1, $reviewed->json('data.documents'));
        $this->assertStringNotContainsString('private-document', $reviewed->getContent());
    }

    #[Test]
    public function approving_a_driver_is_recorded_and_audited(): void
    {
        $pending = Driver::factory()->withVehicle()->at(-4.3167, 15.3000)->create();

        // Audit AP-02 / G-157: not before there is a document to look at.
        $this->asAdmin()->postJson("/api/v1/admin/drivers/{$pending->public_id}/kyc", [
            'decision' => 'approved',
        ])->assertStatus(422);

        Storage::fake('documents');
        Storage::disk('documents')->put('kyc/x.jpg', 'picture');
        $document = DriverDocument::create([
            'driver_id' => $pending->id, 'type' => 'id_card', 'file_path' => 'kyc/x.jpg',
        ]);

        // Staging report S7: not before somebody has opened it.
        $this->asAdmin()->postJson("/api/v1/admin/drivers/{$pending->public_id}/kyc", [
            'decision' => 'approved',
        ])->assertStatus(422)->assertJsonPath('error.details.decision.0', fn (string $m): bool => str_contains($m, 'identity card'));
        $this->assertSame('pending', $document->fresh()->status);

        $this->asAdmin()->get("/api/v1/admin/drivers/{$pending->public_id}/documents/{$document->public_id}")->assertOk();
        $this->assertNotNull($document->fresh()->opened_at);

        $this->asAdmin()->postJson("/api/v1/admin/drivers/{$pending->public_id}/kyc", [
            'decision' => 'approved',
        ])->assertOk()->assertJsonPath('data.kyc_status', 'approved');

        // Audit NF-038: the document is marked reviewed by the decision.
        $this->assertSame('approved', $document->fresh()->status);
        $this->assertNotNull($document->fresh()->reviewed_at);

        $this->assertSame('approved', $pending->fresh()->kyc_status->value);
        $this->assertSame(1, AuditLog::where('action', 'driver.kyc.approved')->count());
        $this->assertCount(1, $pending->fresh()->kycEvents);
    }

    #[Test]
    public function rejecting_or_suspending_a_driver_requires_a_reason(): void
    {
        foreach (['rejected', 'suspended'] as $decision) {
            $this->asAdmin()->postJson("/api/v1/admin/drivers/{$this->driver->public_id}/kyc", [
                'decision' => $decision,
            ])->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');
        }

        $this->assertSame('approved', $this->driver->fresh()->kyc_status->value);
    }

    #[Test]
    public function losing_approval_takes_the_driver_off_the_road_at_once(): void
    {
        $this->assertTrue($this->driver->isOnline());

        $this->asAdmin()->postJson("/api/v1/admin/drivers/{$this->driver->public_id}/kyc", [
            'decision' => 'suspended', 'reason' => 'Document expired',
        ])->assertOk();

        // Left online they would sit in the pool believing they were working
        // and wondering why no offers came.
        $this->assertSame('offline', $this->driver->fresh()->availability);
        $this->assertNull($this->driver->fresh()->idle_since);
    }

    // --- Deliveries and dispatch monitoring ---------------------------------

    #[Test]
    public function a_delivery_shows_its_full_history_and_dispatch_reasoning(): void
    {
        $delivery = $this->assignedDelivery();

        $response = $this->asAdmin()->getJson("/api/v1/admin/deliveries/{$delivery->public_id}")->assertOk();

        $this->assertNotEmpty($response->json('data.events'));
        $this->assertNotEmpty($response->json('data.offers'));
        $this->assertNotEmpty($response->json('data.dispatch_attempts'));
        $this->assertSame('assigned', $response->json('data.stage'));
        $this->assertSame($delivery->branch_h3, $response->json('data.branch_h3'));

        // Rank and score are kept so a dispatch decision can be explained
        // after the fact rather than asserted.
        $this->assertSame(1, $response->json('data.offers.0.rank'));
        $this->assertNotNull($response->json('data.offers.0.score'));
    }

    #[Test]
    public function why_nobody_took_an_order_is_answerable(): void
    {
        $offline = Driver::factory()->approved()->withVehicle()->at(-4.3167, 15.3000)->create();
        $offline->forceFill(['availability' => 'offline'])->save();
        $this->driver->forceFill(['availability' => 'offline'])->save();

        $order = Order::factory()->ready()->create(['branch_id' => $this->gombe->id]);
        $delivery = app(DispatchService::class)->dispatch($order);

        $response = $this->asAdmin()->getJson("/api/v1/admin/deliveries/{$delivery->public_id}")->assertOk();
        $attempt = $response->json('data.dispatch_attempts.0');

        $this->assertSame('no_drivers_available', $attempt['outcome']);
        $this->assertNotEmpty($attempt['rejections']);
        $this->assertSame('offline', $attempt['rejections'][0]['reason']);
    }

    #[Test]
    public function cancelling_a_delivery_requires_a_reason_and_writes_an_audit_row(): void
    {
        $delivery = $this->assignedDelivery();

        $this->asAdmin()->postJson("/api/v1/admin/deliveries/{$delivery->public_id}/cancel", [])
            ->assertStatus(422);

        $this->asAdmin()->postJson("/api/v1/admin/deliveries/{$delivery->public_id}/cancel", [
            'reason' => 'Customer unreachable after three attempts',
        ])->assertOk()->assertJsonPath('data.stage', 'cancelled');

        $audit = AuditLog::where('action', 'delivery.cancelled')->sole();
        $this->assertSame('Customer unreachable after three attempts', $audit->reason);
        $this->assertSame($this->admin->id, $audit->actor_id);
    }

    #[Test]
    public function reassigning_keeps_the_original_delivery_readable(): void
    {
        $delivery = $this->assignedDelivery();
        $replacement = Driver::factory()->readyInGombe()->create();

        $response = $this->asAdmin()->postJson("/api/v1/admin/deliveries/{$delivery->public_id}/reassign", [
            'reason' => 'Driver broke down in Kintambo',
        ])->assertOk();

        // The original is closed and still names the driver who held it -
        // rewriting driver_id would erase what an investigation needs.
        $this->assertSame(DeliveryStage::Reassigned, $delivery->fresh()->stage);
        $this->assertSame($this->driver->id, $delivery->fresh()->driver_id);

        // And the order is back in dispatch, offered to the other driver,
        // without an operator having to remember a second step.
        $this->assertNotSame($delivery->public_id, $response->json('data.id'));
        $this->assertSame(
            $replacement->id,
            Delivery::where('public_id', $response->json('data.id'))->sole()->offers()->sole()->driver_id
        );

        $this->assertSame(1, AuditLog::where('action', 'delivery.reassigned')->count());
    }

    #[Test]
    public function an_administrator_never_sees_the_handover_code_or_its_hash(): void
    {
        $delivery = $this->assignedDelivery();
        $code = app(HandoverService::class)->issue($delivery);

        $response = $this->asAdmin()->getJson("/api/v1/admin/deliveries/{$delivery->public_id}")->assertOk();

        // An administrator has no more business holding the customer's code
        // than a driver does. They see whether it locked, and nothing else.
        $this->assertStringNotContainsString($code, $response->getContent());
        $this->assertStringNotContainsString('$argon2', $response->getContent());
        $this->assertStringNotContainsString('code_hash', $response->getContent());
        $this->assertFalse($response->json('data.handover.locked'));
    }

    #[Test]
    public function the_stuck_filter_returns_only_deliveries_that_have_stalled(): void
    {
        $moving = $this->assignedDelivery();
        $stalled = $this->assignedDelivery(Driver::factory()->readyInGombe()->create());
        $stalled->forceFill(['updated_at' => now()->subMinutes(40)])->saveQuietly();

        $response = $this->asAdmin()->getJson('/api/v1/admin/deliveries?stuck=1')->assertOk();
        $ids = collect($response->json('data'))->pluck('id');

        $this->assertContains($stalled->public_id, $ids);
        $this->assertNotContains($moving->public_id, $ids);
    }

    // --- Promotions ----------------------------------------------------------

    #[Test]
    public function an_administrator_creates_and_activates_a_promotion(): void
    {
        $created = $this->asAdmin()->postJson('/api/v1/admin/promotions', [
            'restaurant_id' => $this->burgerLab->public_id,
            'placement' => PromotionPlacement::ExploreFeatured->value,
            'priority' => 40,
            'starts_at' => now()->toIso8601String(),
            'ends_at' => now()->addWeek()->toIso8601String(),
        ])->assertStatus(201);

        $this->assertSame('scheduled', $created->json('data.state'));
        $this->assertSame('manual', $created->json('data.type'));
        $this->assertSame($this->admin->name, $created->json('data.created_by'));

        $this->asAdmin()->postJson("/api/v1/admin/promotions/{$created->json('data.id')}/state", [
            'state' => 'active',
        ])->assertOk()->assertJsonPath('data.state', 'active');

        $this->assertSame(1, AuditLog::where('action', 'promotion.state_changed')->count());
    }

    #[Test]
    public function an_edit_keeps_the_end_after_the_start_and_cannot_revive_a_stopped_promotion(): void
    {
        // Audit G-158.
        $id = $this->asAdmin()->postJson('/api/v1/admin/promotions', [
            'restaurant_id' => $this->burgerLab->public_id,
            'placement' => PromotionPlacement::ExploreFeatured->value,
            'priority' => 40,
            'starts_at' => now()->toIso8601String(),
            'ends_at' => now()->addWeek()->toIso8601String(),
        ])->assertStatus(201)->json('data.id');

        $this->asAdmin()->patchJson("/api/v1/admin/promotions/{$id}", [
            'ends_at' => now()->subDay()->toIso8601String(),
        ])->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['ends_at']]]);

        $this->asAdmin()->patchJson("/api/v1/admin/promotions/{$id}", ['priority' => 50])->assertOk();

        $this->asAdmin()->postJson("/api/v1/admin/promotions/{$id}/state", ['state' => 'stopped'])->assertOk();

        $this->asAdmin()->patchJson("/api/v1/admin/promotions/{$id}", [
            'ends_at' => now()->addMonth()->toIso8601String(),
        ])->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['state']]]);
    }

    #[Test]
    public function a_suspended_restaurant_cannot_be_promoted_through_the_api(): void
    {
        $suspended = Restaurant::factory()->suspended()->create();

        $this->asAdmin()->postJson('/api/v1/admin/promotions', [
            'restaurant_id' => $suspended->public_id,
            'placement' => PromotionPlacement::ExploreFeatured->value,
            'priority' => 10,
            'starts_at' => now()->toIso8601String(),
        ])->assertStatus(409)->assertJsonPath('error.code', 'RESTAURANT_SUSPENDED');

        $this->assertSame(0, Promotion::count());
    }

    #[Test]
    public function a_promotion_cannot_be_pinned_to_another_restaurants_branch(): void
    {
        $other = Restaurant::factory()->create();
        $otherBranch = Branch::factory()->create(['restaurant_id' => $other->id]);

        $this->asAdmin()->postJson('/api/v1/admin/promotions', [
            'restaurant_id' => $this->burgerLab->public_id,
            'branch_id' => $otherBranch->public_id,
            'placement' => PromotionPlacement::ExploreFeatured->value,
            'priority' => 10,
            'starts_at' => now()->toIso8601String(),
        ])->assertStatus(404);
    }

    #[Test]
    public function the_preview_shows_placement_and_orderability_separately(): void
    {
        $closed = Branch::factory()->create(['restaurant_id' => $this->burgerLab->id, 'name' => 'No Hours']);

        Promotion::factory()->priority(90)->create([
            'restaurant_id' => $this->burgerLab->id,
            'branch_id' => $closed->id,
        ]);

        $response = $this->asAdmin()->getJson('/api/v1/admin/promotions/preview')->assertOk();
        $first = $response->json('data.results.0');

        // Promotion buys position, never permission - and an administrator
        // should be able to see that before activating anything.
        $this->assertTrue($first['promoted']);
        $this->assertFalse($first['orderable']);
        $this->assertSame('No Hours', $first['branch']);
    }

    // --- Restaurants ---------------------------------------------------------

    #[Test]
    public function suspending_a_restaurant_requires_a_reason_and_is_audited(): void
    {
        $this->asAdmin()->postJson("/api/v1/admin/restaurants/{$this->burgerLab->public_id}/status", [
            'status' => 'suspended',
        ])->assertStatus(422);

        $this->asAdmin()->postJson("/api/v1/admin/restaurants/{$this->burgerLab->public_id}/status", [
            'status' => 'suspended', 'reason' => 'Repeated hygiene complaints',
        ])->assertOk()->assertJsonPath('data.status', 'suspended');

        $this->assertFalse($this->burgerLab->fresh()->isOrderable());
        $this->assertSame(
            'Repeated hygiene complaints',
            AuditLog::where('action', 'restaurant.status.suspended')->sole()->reason
        );
    }

    #[Test]
    public function an_owner_created_by_an_administrator_gets_no_usable_password(): void
    {
        $this->asAdmin()->postJson('/api/v1/admin/owners', [
            'name' => 'New Owner',
            'email' => 'new@burgerlab.test',
            'restaurant_id' => $this->burgerLab->public_id,
        ])->assertStatus(201);

        $user = User::where('email', 'new@burgerlab.test')->sole();
        $this->assertTrue($user->hasRole('restaurant_owner'));

        // A random secret nobody holds: the account is unusable until a reset,
        // so no shared password is minted by an administrative action.
        $this->assertFalse(Hash::check('password', $user->password));
        $this->assertSame(1, RestaurantUser::where('user_id', $user->id)->where('role', 'owner')->count());
    }

    // --- Audit and dashboard -------------------------------------------------

    #[Test]
    public function the_audit_log_is_filterable_and_names_the_actor(): void
    {
        $delivery = $this->assignedDelivery();
        $this->asAdmin()->postJson("/api/v1/admin/deliveries/{$delivery->public_id}/cancel", [
            'reason' => 'Test cancellation',
        ])->assertOk();

        $response = $this->asAdmin()->getJson('/api/v1/admin/audit-logs?action=delivery.')->assertOk();

        $this->assertSame('delivery.cancelled', $response->json('data.0.action'));
        $this->assertSame($this->admin->name, $response->json('data.0.actor'));
        $this->assertSame('tastylife_admin', $response->json('data.0.actor_role'));
        $this->assertSame('Test cancellation', $response->json('data.0.reason'));
        // Which delivery, by its order's reference (audit NF-139).
        $this->assertNotNull($response->json('data.0.subject_id'));
        $this->assertMatchesRegularExpression('/\S/', (string) $response->json('data.0.subject_label'));

        // Whole days: an entry made today is inside "to today" (audit AP-12).
        $today = now('Africa/Kinshasa')->toDateString();
        $this->asAdmin()->getJson("/api/v1/admin/audit-logs?action=delivery.&from={$today}&to={$today}")
            ->assertOk()->assertJsonPath('data.0.action', 'delivery.cancelled');
    }

    #[Test]
    public function the_dashboard_reports_operational_counts(): void
    {
        $this->assignedDelivery();

        $response = $this->asAdmin()->getJson('/api/v1/admin/dashboard')->assertOk();

        $this->assertSame(1, $response->json('data.deliveries.in_flight'));
        $this->assertSame(1, $response->json('data.drivers.online'));
        $this->assertSame(1, $response->json('data.dispatch.offers_today'));
        $this->assertEqualsWithDelta(100.0, $response->json('data.dispatch.acceptance_rate'), 0.01);
    }

    #[Test]
    public function an_acceptance_rate_with_no_offers_is_null_rather_than_zero(): void
    {
        // A rate over no offers is not a number, and reporting 0% would read
        // as "nobody is accepting" on a quiet morning.
        $this->asAdmin()->getJson('/api/v1/admin/dashboard')
            ->assertOk()->assertJsonPath('data.dispatch.acceptance_rate', null);
    }

    // --- Demo affordance ------------------------------------------------------

    #[Test]
    public function the_demo_endpoint_reissues_the_handover_code_and_audits_it(): void
    {
        config(['demo.endpoints_enabled' => true]);
        $delivery = $this->assignedDelivery();
        $delivery->order->forceFill(['reference' => 'TL-DEMO99'])->save();

        $response = $this->asAdmin()
            ->getJson("/api/v1/admin/demo/handover-code/{$delivery->public_id}")->assertOk();

        $code = $response->json('data.code');
        $this->assertMatchesRegularExpression('/^\d{4}$/', $code);

        // Re-issued, not revealed: the stored value is an Argon2id hash and
        // there is no way back from it.
        $this->assertTrue(Hash::check($code, $delivery->fresh()->handoverCode->code_hash));
        $this->assertSame(1, AuditLog::where('action', 'demo.handover_code.reissued')->count());
    }

    #[Test]
    public function the_demo_endpoint_does_not_exist_when_disabled(): void
    {
        config(['demo.endpoints_enabled' => false]);
        $delivery = $this->assignedDelivery();
        $delivery->order->forceFill(['reference' => 'TL-DEMO98'])->save();

        // 404 rather than 403, so a deployment that does not intend to have
        // this endpoint cannot be probed for it.
        $this->asAdmin()
            ->getJson("/api/v1/admin/demo/handover-code/{$delivery->public_id}")
            ->assertStatus(404);
    }

    #[Test]
    public function the_demo_endpoint_refuses_orders_it_did_not_seed(): void
    {
        config(['demo.endpoints_enabled' => true]);
        $delivery = $this->assignedDelivery();

        // A perfectly real delivery, just not a seeded demo one. Without this
        // rule the endpoint would re-issue the handover code for anything in a
        // local database - including a restore from a production dump, which
        // is exactly how people reproduce bugs.
        $this->assertStringStartsNotWith('TL-DEMO', $delivery->order->reference);

        $this->asAdmin()
            ->getJson("/api/v1/admin/demo/handover-code/{$delivery->public_id}")
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'NOT_FOUND');

        $this->assertSame(0, AuditLog::where('action', 'demo.handover_code.reissued')->count());
    }

    #[Test]
    public function a_driver_cannot_reach_the_demo_endpoint(): void
    {
        config(['demo.endpoints_enabled' => true]);
        $delivery = $this->assignedDelivery();
        $delivery->order->forceFill(['reference' => 'TL-DEMO97'])->save();

        // The whole point of the code is that the device verifying it never
        // learns it. A driver reaching this would undo that completely.
        $this->actingAs($this->driver->user)
            ->getJson("/api/v1/admin/demo/handover-code/{$delivery->public_id}")
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'FORBIDDEN');
    }
}
