<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Application\Privacy\Consents;
use App\Domain\Accounts\AdminRole;
use App\Domain\Providers\PushGateway;
use App\Models\Customer;
use App\Models\DeviceToken;
use App\Models\MarketingCampaign;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Ready-made automatic campaigns (owner request, 13 Dec 2026): off until
 * reviewed and launched, in English and French, and keeping consent, quiet
 * hours and the weekly limit like every campaign.
 */
final class MarketingTemplatesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** @var PushGateway&object{published: list<array<string, mixed>>} */
    private PushGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->admin = User::factory()->admin()->create();
        // 12:00 in Kinshasa (UTC+1): outside quiet hours, after 11:30.
        $this->travelTo(CarbonImmutable::parse('2026-12-12 11:00:00', 'UTC'));
        config(['marketing.use_outbox' => false]);

        $this->gateway = new class implements PushGateway
        {
            /** @var list<array<string, mixed>> */
            public array $published = [];

            public function publish(string $key, array $notification): void
            {
                $this->published[] = $notification;
            }

            public function name(): string
            {
                return 'capture';
            }
        };
        $this->app->instance(PushGateway::class, $this->gateway);
    }

    private function customer(bool $offers = true, string $locale = 'fr'): Customer
    {
        $customer = Customer::factory()->create(['user_id' => User::factory()->create(['name' => 'Amani Kabeya'])->id, 'name' => 'Amani Kabeya', 'notify_offers' => $offers]);
        DeviceToken::create([
            'user_id' => $customer->user_id, 'app' => 'customer', 'platform' => 'android', 'token' => 'tok-'.Str::random(8),
            'locale' => $locale, 'last_seen_at' => now(), 'install_id' => (string) Str::uuid(),
        ]);
        if ($offers) {
            app(Consents::class)->record(User::query()->findOrFail($customer->user_id), 'customer', ['marketing_push' => true], 'settings');
        }

        return $customer;
    }

    private function add(string $key): TestResponse
    {
        return $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/marketing/templates/{$key}");
    }

    private function launch(string $id): TestResponse
    {
        return $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/marketing/campaigns/{$id}/launch");
    }

    #[Test]
    public function the_five_ready_made_campaigns_are_listed_in_english_and_french_and_none_is_on(): void
    {
        $list = $this->actingAs($this->admin)->getJson('/api/v1/admin/marketing/templates')->assertOk()->json('data');

        $this->assertSame(['cart_left', 'first_order', 'gone_quiet', 'birthday', 'lunchtime'], array_column($list, 'key'));
        foreach ($list as $template) {
            $this->assertNull($template['campaign']);
            $this->assertNotSame('', $template['title_fr']);
            $this->assertNotSame($template['body_en'], $template['body_fr']);
        }
        $this->assertSame(0, MarketingCampaign::query()->count());

        $this->actingAs(User::factory()->adminWith(AdminRole::Auditor)->create())
            ->getJson('/api/v1/admin/marketing/templates')->assertForbidden();
    }

    #[Test]
    public function adding_one_makes_a_draft_that_sends_nothing_until_it_is_launched(): void
    {
        $customer = $this->customer();
        $customer->forceFill(['birthday' => '1990-12-12'])->save();
        $declined = $this->customer(offers: false);
        $declined->forceFill(['birthday' => '1991-12-12'])->save();

        $id = (string) $this->add('birthday')->assertCreated()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.trigger', 'birthday')
            ->assertJsonPath('data.frequency_cap', 3)
            ->assertJsonPath('data.respect_quiet_hours', true)
            ->json('data.id');

        // Twice is the same one, not a second campaign.
        $this->add('birthday')->assertOk()->assertJsonPath('data.id', $id);
        $this->assertSame('birthday', MarketingCampaign::query()->where('public_id', $id)->value('template'));

        $this->artisan('marketing:triggers')->assertSuccessful();
        $this->assertSame([], $this->gateway->published);

        $this->launch($id)->assertOk()->assertJsonPath('data.status', 'running');
        $this->artisan('marketing:triggers')->assertSuccessful();

        // Only the customer who agreed to offers, in their language.
        $this->assertCount(1, $this->gateway->published);
        $this->assertSame('Joyeux anniversaire, Amani !', $this->gateway->published[0]['deliveries'][0]['title']);

        $list = $this->actingAs($this->admin)->getJson('/api/v1/admin/marketing/templates')->json('data');
        $this->assertSame(['id' => $id, 'status' => 'running'], collect($list)->firstWhere('key', 'birthday')['campaign']);

        $this->add('nothing_like_this')->assertNotFound();
    }

    #[Test]
    public function the_lunchtime_offer_keeps_its_time_even_when_launched_days_later(): void
    {
        $id = (string) $this->add('lunchtime')->assertCreated()
            ->assertJsonPath('data.type', 'recurring')
            ->assertJsonPath('data.recurrence', 'daily')
            // The next 11:30 in Kinshasa.
            ->assertJsonPath('data.send_at', '2026-12-13T10:30:00+00:00')
            ->json('data.id');
        $this->customer();

        // Reviewed and switched on three days later, in the afternoon.
        $this->travelTo(CarbonImmutable::parse('2026-12-15 14:00:00', 'UTC'));
        $this->launch($id)->assertOk()->assertJsonPath('data.status', 'scheduled');

        $this->assertSame([], $this->gateway->published, 'Not sent at the moment it was switched on.');
        $this->assertSame('2026-12-16T10:30:00+00:00', MarketingCampaign::query()->where('public_id', $id)->firstOrFail()->next_run_at?->toIso8601String());

        $this->travelTo(CarbonImmutable::parse('2026-12-16 10:31:00', 'UTC'));
        $this->artisan('marketing:tick')->assertSuccessful();
        $this->assertSame('2026-12-17T10:30:00+00:00', MarketingCampaign::query()->where('public_id', $id)->firstOrFail()->next_run_at?->toIso8601String());
    }
}
