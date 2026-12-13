<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Domain\Deliveries\DeliveryStage;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\HelpArticle;
use App\Models\Order;
use App\Models\SupportCase;
use App\Models\SupportTeam;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * Support teams, cases with response and resolution targets, and help
 * articles in English and French (audit G-129).
 */
final class SupportTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));
        $this->buildShop();
        $this->admin = User::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function a_drivers_help_request_opens_one_urgent_case_for_operations(): void
    {
        $driver = Driver::factory()->approved()->online()->create();
        $order = Order::factory()->create(['branch_id' => $this->branch->id, 'customer_id' => $this->customer->id, 'status' => 'picked_up']);
        $delivery = Delivery::factory()->create([
            'order_id' => $order->id,
            'driver_id' => $driver->id,
            'stage' => DeliveryStage::Arrived,
            'payout_centimes' => 200000,
        ]);

        $first = $this->actingAs($driver->user)->postJson("/api/v1/driver/delivery/{$delivery->public_id}/help", ['reason' => 'Gate locked'],
            ['Idempotency-Key' => 'h-1'])->assertOk()->json('data.case_reference');
        $again = $this->actingAs($driver->user)->postJson("/api/v1/driver/delivery/{$delivery->public_id}/help", ['reason' => 'Still locked'],
            ['Idempotency-Key' => 'h-2'])->assertOk()->json('data.case_reference');

        $this->assertSame($first, $again);
        $case = SupportCase::firstOrFail();
        $this->assertSame('urgent', $case->priority);
        $this->assertSame('operations', $case->team?->code);
        // Urgent: five minutes to answer.
        $this->assertTrue($case->respond_by->equalTo(now()->addMinutes(5)));
    }

    #[Test]
    public function a_missed_target_is_flagged_and_stays_flagged(): void
    {
        $order = $this->deliveredOrder();
        $this->actingAs($this->customerUser())->postJson("/api/v1/customer/orders/{$order->public_id}/help", [
            'topic' => 'order_wrong', 'message' => 'Cold food',
        ], ['Idempotency-Key' => 'c-1'])->assertCreated();

        $case = SupportCase::firstOrFail();
        $this->assertSame('normal', $case->priority);
        $this->assertSame('customer-care', $case->team?->code);

        Carbon::setTestNow(now()->addMinutes(61));
        $this->artisan('support:flag-breaches')->assertSuccessful();
        $this->assertNotNull($case->fresh()->response_breached_at);
        $this->assertNull($case->fresh()->resolution_breached_at);

        // Answering late does not clear the flag.
        $this->actingAs($this->admin)->postJson("/api/v1/admin/support/cases/{$case->public_id}/actions", ['action' => 'acknowledge'])
            ->assertOk()->assertJsonPath('data.status', 'acknowledged')->assertJsonPath('data.response_breached', true);

        $this->actingAs($this->admin)->getJson('/api/v1/admin/support/cases?breached=1')->assertOk()->assertJsonCount(1, 'data');
    }

    #[Test]
    public function an_unanswered_case_that_misses_its_target_moves_up_once(): void
    {
        // Staging report R11: every open case had missed its target for days
        // and nothing moved it up the queue.
        $order = $this->deliveredOrder();
        $this->actingAs($this->customerUser())->postJson("/api/v1/customer/orders/{$order->public_id}/help", [
            'topic' => 'order_wrong', 'message' => 'Cold food',
        ], ['Idempotency-Key' => 'c-esc'])->assertCreated();
        $case = SupportCase::firstOrFail();
        $this->assertSame('normal', $case->priority);

        Carbon::setTestNow(now()->addMinutes(61));
        $this->artisan('support:flag-breaches')->assertSuccessful();
        $this->artisan('support:flag-breaches')->assertSuccessful();

        $this->assertSame('high', $case->fresh()?->priority);
        $this->assertSame(1, $case->events()->where('action', 'escalated')->count());
    }

    #[Test]
    public function a_case_is_assigned_within_a_team_and_resolved(): void
    {
        $order = $this->deliveredOrder();
        $this->actingAs($this->customerUser())->postJson("/api/v1/customer/orders/{$order->public_id}/help", ['topic' => 'payment'],
            ['Idempotency-Key' => 'c-2'])->assertCreated();
        $case = SupportCase::firstOrFail();
        $team = SupportTeam::where('code', 'customer-care')->firstOrFail();
        $agent = User::factory()->admin()->create();

        // Not in the team yet.
        $this->actingAs($this->admin)->postJson("/api/v1/admin/support/cases/{$case->public_id}/actions", [
            'action' => 'assign', 'team' => 'customer-care', 'assignee_id' => $agent->public_id,
        ])->assertStatus(422);

        $this->actingAs($this->admin)->putJson("/api/v1/admin/support/teams/{$team->public_id}/members", ['members' => [$agent->public_id]])->assertOk();
        $this->actingAs($this->admin)->postJson("/api/v1/admin/support/cases/{$case->public_id}/actions", [
            'action' => 'assign', 'team' => 'customer-care', 'assignee_id' => $agent->public_id,
        ])->assertOk()->assertJsonPath('data.assignee', $agent->name);

        $this->actingAs($this->admin)->postJson("/api/v1/admin/support/cases/{$case->public_id}/actions", [
            'action' => 'resolve', 'resolution_code' => 'answered', 'note' => 'Explained the refund',
        ])->assertOk()->assertJsonPath('data.status', 'resolved')
            ->assertJsonPath('data.events.2.note', 'Explained the refund');
    }

    #[Test]
    public function targets_are_admin_editable(): void
    {
        $this->actingAs($this->admin)->putJson('/api/v1/admin/support/targets', ['targets' => [
            ['priority' => 'normal', 'response_minutes' => 30, 'resolution_minutes' => 10],
        ]])->assertStatus(422);

        $this->actingAs($this->admin)->putJson('/api/v1/admin/support/targets', ['targets' => [
            ['priority' => 'normal', 'response_minutes' => 30, 'resolution_minutes' => 600],
        ]])->assertOk();

        $order = $this->deliveredOrder();
        $this->actingAs($this->customerUser())->postJson("/api/v1/customer/orders/{$order->public_id}/help", ['topic' => 'other'],
            ['Idempotency-Key' => 'c-3'])->assertCreated()->assertJsonPath('data.respond_by', now()->addMinutes(30)->toIso8601String());
    }

    #[Test]
    public function help_answers_match_the_app(): void
    {
        // No internal "demo mode" wording, and the questions customers ask
        // most are answered (TL-031, TL-049).
        $this->assertSame(0, HelpArticle::where('body_en', 'like', '%demo mode%')->count());
        $this->assertSame(0, HelpArticle::where('body_fr', 'like', '%mode démo%')->count());
        foreach (['refunds', 'cancel-order', 'order-problem', 'pick-up', 'order-for-later'] as $slug) {
            $this->assertTrue(HelpArticle::where('slug', $slug)->where('published', true)->exists(), $slug);
        }
        $this->getJson('/api/v1/customer/help/articles?q=refund')->assertOk()->assertJsonPath('data.0.title', 'How do refunds work?');
    }

    #[Test]
    public function help_articles_are_shown_in_the_customers_language_and_only_when_published(): void
    {
        $this->getJson('/api/v1/customer/help/articles')->assertOk()->assertJsonCount(9, 'data')
            ->assertJsonPath('data.0.title', 'How do I track my order?');
        $this->getJson('/api/v1/customer/help/articles', ['Accept-Language' => 'fr'])->assertOk()
            ->assertJsonPath('data.0.title', 'Comment suivre ma commande ?');

        $id = $this->actingAs($this->admin)->postJson('/api/v1/admin/help-articles', [
            'slug' => 'brazzaville', 'category' => 'delivery', 'title_en' => 'Do you deliver in Brazzaville?', 'title_fr' => 'Livrez-vous à Brazzaville ?',
            'body_en' => 'Not yet.', 'body_fr' => 'Pas encore.',
        ])->assertCreated()->json('data.id');

        // A draft is not shown.
        $this->getJson('/api/v1/customer/help/articles?q=brazzaville')->assertOk()->assertJsonCount(0, 'data');

        $this->actingAs($this->admin)->patchJson("/api/v1/admin/help-articles/{$id}", ['published' => true])->assertOk();
        $this->getJson('/api/v1/customer/help/articles?q=brazzaville', ['Accept-Language' => 'fr'])->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.body', 'Pas encore.');

        $this->assertSame(10, HelpArticle::count());
        $this->actingAs($this->owner)->getJson('/api/v1/admin/help-articles')->assertForbidden();
    }
}
