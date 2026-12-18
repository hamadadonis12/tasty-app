<?php

declare(strict_types=1);

namespace Tests\Feature\Customers;

use App\Application\Growth\PlusMembership;
use App\Application\Growth\PlusSettings;
use App\Domain\Customers\PlusCharges;
use App\Domain\Payments\PaymentGateway;
use App\Events\PlusPaymentFailed;
use App\Events\PlusPaymentSucceeded;
use App\Events\PushRequested;
use App\Models\AuditLog;
use App\Models\Payment;
use App\Models\PlusPlan;
use App\Models\PlusSubscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * TastyLife Plus from joining to its end (docs/ops/tastylife-plus.md): a
 * trial or gift given in the console, the customer's own view, paying while
 * no provider is connected ("coming soon"), a paid start and renewal by
 * the payment's outcome, reminders that follow the customer's switch, and
 * guests kept out.
 */
final class TastyLifePlusTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private User $admin;

    private PlusPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-03 10:00:00', 'UTC'));
        $this->buildShop();
        $this->admin = User::factory()->admin()->create();
        $this->plan = PlusPlan::query()->create([
            'code' => 'monthly',
            'name_en' => 'Plus monthly',
            'name_fr' => 'Plus mensuel',
            'price_minor' => 1500000,
            'currency' => 'CDF',
            'period_days' => 30,
            'benefits' => ['free_delivery' => ['enabled' => true]],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function grant(string $source = 'trial', string $endsAt = '2026-12-17T10:00:00Z'): string
    {
        return $this->actingAs($this->admin)->postJson('/api/v1/admin/plus/subscribers', [
            'customer_id' => $this->customer->public_id,
            'plan_id' => $this->plan->public_id,
            'source' => $source,
            'ends_at' => $endsAt,
            'note' => 'Launch trial',
        ], ['Idempotency-Key' => 'grant-'.$source.$endsAt])->assertCreated()->json('data.id');
    }

    /** Paying switched on, with a provider that accepts every charge. */
    private function payingOn(): void
    {
        app(PlusSettings::class)->save(['payments_enabled' => true], $this->admin);
        $this->app->instance(PlusCharges::class, new class implements PlusCharges
        {
            /** @var list<int> */
            public array $charged = [];

            public function available(): bool
            {
                return true;
            }

            public function charge(int $subscriptionId, int $customerId, int $amountMinor, string $currency, string $method, string $payerPhone): array
            {
                $this->charged[] = $subscriptionId;

                return ['payment_id' => 'p-'.$subscriptionId, 'status' => 'processing'];
            }
        });
    }

    #[Test]
    public function an_administrator_gives_a_trial_the_customer_sees_it_and_a_second_is_refused(): void
    {
        $id = $this->grant();

        $this->assertTrue(AuditLog::query()->where('action', 'plus.granted')->exists());
        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/plus')
            ->assertOk()
            ->assertJsonPath('data.subscription.id', $id)
            ->assertJsonPath('data.subscription.status', 'active')
            ->assertJsonPath('data.subscription.source', 'trial')
            ->assertJsonPath('data.subscription.renews', false)
            ->assertJsonPath('data.plans.0.name', 'Plus monthly')
            ->assertJsonPath('data.plans.0.benefits.free_delivery', true)
            ->assertJsonPath('data.payments.available', false);

        // One live membership per customer.
        $this->actingAs($this->admin)->postJson('/api/v1/admin/plus/subscribers', [
            'customer_id' => $this->customer->public_id, 'plan_id' => $this->plan->public_id,
            'source' => 'gift', 'ends_at' => '2027-01-30T10:00:00Z',
        ], ['Idempotency-Key' => 'grant-again'])->assertUnprocessable();

        // The badge on the points answer.
        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/loyalty')->assertOk()->assertJsonPath('data.plus.member', true);
    }

    #[Test]
    public function extend_and_cancel_are_audited_and_cancel_keeps_the_period(): void
    {
        $id = $this->grant('gift');

        $this->actingAs($this->admin)->postJson("/api/v1/admin/plus/subscriptions/{$id}/extend", ['ends_at' => '2027-01-10T10:00:00Z'])
            ->assertOk()->assertJsonPath('data.ends_at', '2027-01-10T10:00:00+00:00');
        $this->assertTrue(AuditLog::query()->where('action', 'plus.extended')->exists());

        // The customer's own cancel: benefits stay until the end date.
        $this->actingAs($this->customerUser())->postJson('/api/v1/customer/plus/cancel')
            ->assertOk()->assertJsonPath('data.subscription.cancelled', true)->assertJsonPath('data.subscription.status', 'active');
        $this->assertNotNull(app(PlusMembership::class)->current((int) $this->customer->id));

        // An administrator can end it at once.
        $this->actingAs($this->admin)->postJson("/api/v1/admin/plus/subscriptions/{$id}/cancel", ['immediately' => true, 'reason' => 'Asked by phone'])
            ->assertOk()->assertJsonPath('data.status', 'expired')->assertJsonPath('data.end_reason', 'cancelled_by_admin');
        $this->assertNull(app(PlusMembership::class)->current((int) $this->customer->id));
        $this->assertTrue(AuditLog::query()->where('action', 'plus.ended')->exists());
    }

    #[Test]
    public function a_trial_ends_by_itself_after_a_reminder_that_follows_the_order_updates_switch(): void
    {
        $this->customerUser();
        $this->grant('trial', '2026-12-05T10:00:00Z');
        Event::fake([PushRequested::class]);

        // Two days before the end, within the three reminder days.
        app(PlusMembership::class)->run();
        Event::assertDispatched(PushRequested::class, fn (PushRequested $e): bool => $e->message[0] === 'TastyLife Plus ends soon');

        Carbon::setTestNow(Carbon::parse('2026-12-05 10:01:00', 'UTC'));
        $this->customer->forceFill(['notify_order_updates' => false])->save();
        app(PlusMembership::class)->run();

        $sub = PlusSubscription::query()->firstOrFail();
        $this->assertSame('expired', $sub->status);
        $this->assertSame('trial_ended', $sub->end_reason);
        // "Order updates" off: no "has ended" push.
        Event::assertNotDispatched(PushRequested::class, fn (PushRequested $e): bool => $e->message[0] === 'Your TastyLife Plus has ended');
    }

    #[Test]
    public function joining_says_coming_soon_while_paying_is_off(): void
    {
        $this->actingAs($this->customerUser())->postJson('/api/v1/customer/plus/join', [
            'plan_id' => $this->plan->public_id, 'method' => 'mpesa', 'payer_phone' => '+243850000001',
        ], ['Idempotency-Key' => 'join-1'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'PAYMENT_NOT_POSSIBLE')
            ->assertJsonPath('error.details.hint', 'plus_coming_soon');

        $this->assertSame(0, PlusSubscription::query()->count());
    }

    #[Test]
    public function a_paid_membership_starts_when_the_money_is_confirmed_and_renews_the_same_way(): void
    {
        $this->payingOn();

        $this->actingAs($this->customerUser())->postJson('/api/v1/customer/plus/join', [
            'plan_id' => $this->plan->public_id, 'method' => 'mpesa', 'payer_phone' => '+243850000001',
        ], ['Idempotency-Key' => 'join-2'])->assertStatus(202)->assertJsonPath('data.subscription.status', 'pending_payment');

        $sub = PlusSubscription::query()->firstOrFail();
        $this->assertNull(app(PlusMembership::class)->current((int) $this->customer->id));

        event(new PlusPaymentSucceeded((int) $sub->id, 1500000, 'CDF'));
        $sub->refresh();
        $this->assertSame('active', $sub->status);
        $this->assertSame('2027-01-02', $sub->ends_at?->toDateString());

        // The period ends: the next payment is asked for, the membership
        // stays on through the grace days, then renews when paid.
        Carbon::setTestNow(Carbon::parse('2027-01-02 10:05:00', 'UTC'));
        app(PlusMembership::class)->run();
        $sub->refresh();
        $this->assertNotNull($sub->renewal_requested_at);
        $this->assertNotNull(app(PlusMembership::class)->current((int) $this->customer->id));

        event(new PlusPaymentSucceeded((int) $sub->id, 1500000, 'CDF'));
        $this->assertSame('2027-02-01', $sub->fresh()?->ends_at?->toDateString());
    }

    #[Test]
    public function an_unpaid_renewal_ends_after_the_grace_days_and_a_failed_first_payment_ends_the_request(): void
    {
        $this->payingOn();
        $sub = PlusSubscription::query()->create([
            'customer_id' => $this->customer->id, 'plus_plan_id' => $this->plan->id, 'status' => 'active', 'source' => 'paid',
            'starts_at' => now()->subDays(30), 'ends_at' => now()->subMinute(), 'price_minor' => 1500000, 'currency' => 'CDF', 'payment_method' => 'mpesa',
        ]);

        app(PlusMembership::class)->run();
        Carbon::setTestNow(Carbon::parse('2026-12-06 10:00:00', 'UTC'));
        app(PlusMembership::class)->run();
        $this->assertSame('renewal_not_paid', $sub->fresh()?->end_reason);

        $pending = PlusSubscription::query()->create([
            'customer_id' => $this->customer->id, 'plus_plan_id' => $this->plan->id, 'status' => 'pending_payment', 'source' => 'paid',
            'price_minor' => 1500000, 'currency' => 'CDF', 'payment_method' => 'mpesa',
        ]);
        event(new PlusPaymentFailed((int) $pending->id, 'declined'));
        $this->assertSame('failed', $pending->fresh()?->status);
    }

    #[Test]
    public function a_membership_payment_is_a_payment_of_its_own_through_the_gateway(): void
    {
        config(['payments.gateway' => 'simulated']);
        $this->app->forgetInstance(PaymentGateway::class);
        app(PlusSettings::class)->save(['payments_enabled' => true], $this->admin);

        $this->actingAs($this->customerUser())->postJson('/api/v1/customer/plus/join', [
            'plan_id' => $this->plan->public_id, 'method' => 'orange_money', 'payer_phone' => '+243850000001',
        ], ['Idempotency-Key' => 'join-3'])->assertStatus(202);

        $payment = Payment::query()->where('purpose', 'plus')->firstOrFail();
        $this->assertNull($payment->order_id);
        $this->assertSame(1500000, (int) $payment->amount_centimes);
        $this->assertSame((int) PlusSubscription::query()->value('id'), (int) $payment->getAttribute('plus_subscription_id'));
    }

    #[Test]
    public function guests_get_no_points_or_plus_and_customers_need_the_permission_to_manage_it(): void
    {
        $this->getJson('/api/v1/customer/plus')->assertUnauthorized();
        $this->getJson('/api/v1/customer/loyalty')->assertUnauthorized();
        $this->postJson('/api/v1/customer/loyalty/vouchers', ['option' => 'free_delivery_voucher'], ['Idempotency-Key' => 'g-1'])->assertUnauthorized();

        $this->actingAs($this->customerUser())->getJson('/api/v1/admin/plus/subscribers')->assertForbidden();
        $this->actingAs($this->customerUser())->getJson('/api/v1/admin/loyalty-programme')->assertForbidden();
    }

    #[Test]
    public function plans_are_made_and_changed_in_the_console_with_their_benefits(): void
    {
        $id = $this->actingAs($this->admin)->postJson('/api/v1/admin/plus/plans', [
            'code' => 'yearly', 'name_en' => 'Plus yearly', 'name_fr' => 'Plus annuel', 'price_minor' => 15000000,
            'currency' => 'CDF', 'period_days' => 365,
            'benefits' => ['free_delivery' => ['enabled' => true, 'min_order_minor' => 1000000, 'max_per_month' => 10, 'waive' => ['small_order' => true]],
                'points_multiplier_percent' => 300],
        ])->assertCreated()
            ->assertJsonPath('data.benefits.free_delivery.max_per_month', 10)
            ->assertJsonPath('data.benefits.free_delivery.waive.delivery', true)
            ->assertJsonPath('data.benefits.free_delivery.waive.small_order', true)
            ->json('data.id');

        $this->actingAs($this->admin)->patchJson("/api/v1/admin/plus/plans/{$id}", ['price_minor' => 12000000, 'benefits' => ['free_delivery' => ['max_per_month' => 0]]])
            ->assertOk()->assertJsonPath('data.price_minor', 12000000)->assertJsonPath('data.benefits.free_delivery.max_per_month', 0)
            ->assertJsonPath('data.benefits.points_multiplier_percent', 300);
        $this->assertTrue(AuditLog::query()->where('action', 'plus_plan.updated')->exists());

        // The test gateway is the simulated one, which accepts payments.
        $this->actingAs($this->admin)->patchJson('/api/v1/admin/plus/settings', ['payments_enabled' => true])
            ->assertOk()->assertJsonPath('data.payments_enabled', true)->assertJsonPath('data.provider_connected', true);
        $this->assertTrue(AuditLog::query()->where('action', 'settings.plus.changed')->exists());
    }

    #[Test]
    public function a_new_customer_starts_the_free_trial_once_while_it_is_switched_on(): void
    {
        // Off by default: nothing offered, and the endpoint refuses.
        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/plus')
            ->assertOk()->assertJsonPath('data.trial.available', false)->assertJsonPath('data.trial.days', 0);
        $this->actingAs($this->customerUser())->postJson('/api/v1/customer/plus/trial', ['plan_id' => $this->plan->public_id])->assertNotFound();

        $this->actingAs($this->admin)->patchJson('/api/v1/admin/plus/settings', ['trial_days' => 14])->assertOk()->assertJsonPath('data.trial_days', 14);
        $this->actingAs($this->customerUser())->getJson('/api/v1/customer/plus')
            ->assertJsonPath('data.trial.available', true)->assertJsonPath('data.trial.days', 14);

        $this->actingAs($this->customerUser())->postJson('/api/v1/customer/plus/trial', ['plan_id' => $this->plan->public_id])
            ->assertCreated()
            ->assertJsonPath('data.subscription.source', 'trial')
            ->assertJsonPath('data.subscription.status', 'active')
            ->assertJsonPath('data.subscription.renews', false)
            ->assertJsonPath('data.trial.available', false);

        $sub = PlusSubscription::query()->where('customer_id', $this->customer->id)->sole();
        $this->assertSame('2026-12-17', $sub->ends_at->toDateString());
        $this->assertSame(0, (int) $sub->price_minor);
        $this->assertTrue(AuditLog::query()->where('action', 'plus.trial_started')->exists());

        // Once only, also after it ends.
        $sub->update(['status' => PlusSubscription::EXPIRED]);
        $this->actingAs($this->customerUser())->postJson('/api/v1/customer/plus/trial', ['plan_id' => $this->plan->public_id])->assertUnprocessable();
    }
}
