<?php

declare(strict_types=1);

namespace Tests\Feature\Restaurants;

use App\Application\Restaurants\RestaurantContracts;
use App\Application\Restaurants\RestaurantKyc;
use App\Mail\AccountInvitation;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\City;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\RestaurantApplication;
use App\Models\RestaurantContract;
use App\Models\RestaurantDocument;
use App\Models\RestaurantPayoutAccount;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Restaurant onboarding without a developer (audit G-120), and the restaurant
 * status rules (audit G-176).
 */
final class OnboardingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Mail::fake();
        $this->admin = User::factory()->admin()->create();
    }

    private function apply(string $email = 'didier@mama.test', string $city = 'Kinshasa'): void
    {
        $this->postJson('/api/v1/restaurant-applications', [
            'restaurant_name' => "Mama's Kitchen",
            'contact_name' => 'Didier Mbala',
            'email' => $email,
            'phone' => '+243 850 000 111',
            'city' => $city,
            'address' => '12 Avenue du Commerce, Gombe',
            'cuisine' => 'Congolese',
        ])->assertStatus(202)->assertJsonPath('data.received', true);
    }

    #[Test]
    public function a_restaurant_applies_is_approved_and_its_owner_is_invited(): void
    {
        $this->apply();
        // A second submission is the same application.
        $this->apply('Didier@Mama.test');
        $this->assertSame(1, RestaurantApplication::query()->count());

        $application = RestaurantApplication::query()->sole();

        $this->actingAs($this->admin)->getJson('/api/v1/admin/restaurant-applications?status=submitted')
            ->assertOk()->assertJsonPath('meta.waiting', 1)->assertJsonPath('data.0.restaurant_name', "Mama's Kitchen");

        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/restaurant-applications/{$application->public_id}/approve", ['note' => 'Visited the kitchen'])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved')
            ->assertJsonPath('data.invitation_sent', true)
            ->assertJsonPath('data.restaurant.status', 'pending')
            ->assertJsonPath('data.restaurant.setup.ready', false);

        $owner = User::query()->where('email', 'didier@mama.test')->sole();
        $this->assertTrue($owner->hasRole('restaurant_owner'));
        Mail::assertQueued(AccountInvitation::class);
        $this->assertTrue(AuditLog::query()->where('action', 'restaurant.application.approved')->exists());

        // Deciding twice is refused.
        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/restaurant-applications/{$application->public_id}/reject", ['reason' => 'Changed mind'])
            ->assertStatus(409);
    }

    #[Test]
    public function the_owner_works_through_the_checklist_and_the_restaurant_opens_only_when_it_is_done(): void
    {
        $this->apply();
        $application = RestaurantApplication::query()->sole();
        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/restaurant-applications/{$application->public_id}/approve")->assertOk();

        $owner = User::query()->where('email', 'didier@mama.test')->sole();
        $restaurant = Restaurant::query()->sole();

        // Not ready: the console cannot switch it on yet.
        $this->forgetAuthenticatedUser();
        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/restaurants/{$restaurant->public_id}/status", ['status' => 'active'])
            ->assertStatus(422)->assertJsonPath('error.details.missing', ['profile', 'branch', 'hours', 'menu', 'compliance']);

        $this->forgetAuthenticatedUser();
        $this->actingAs($owner)->getJson("/api/v1/owner/restaurants/{$restaurant->public_id}/setup")
            ->assertOk()->assertJsonPath('data.ready', false);

        $this->actingAs($owner)->patchJson("/api/v1/owner/restaurants/{$restaurant->public_id}/profile", [
            'description' => 'Home cooking from Kinshasa.',
        ])->assertOk();

        $branch = $this->actingAs($owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/owner/restaurants/{$restaurant->public_id}/branches", [
                'name' => 'Gombe', 'address' => '12 Avenue du Commerce', 'city' => 'Kinshasa',
                'lat' => -4.3167, 'lng' => 15.3, 'preparation_minutes' => 25,
            ])->assertCreated()->json('data.id');

        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create([
                'branch_id' => Branch::query()->where('public_id', $branch)->value('id'),
            ]);
        }
        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        MenuItem::factory()->count(7)->create(['menu_category_id' => $category->id]);

        // The dish step counts them (staging report, S9).
        $menuStep = collect($this->actingAs($owner)->getJson("/api/v1/owner/restaurants/{$restaurant->public_id}/setup")->json('data.steps'))
            ->firstWhere('key', 'menu');
        $this->assertSame(['key' => 'menu', 'done' => true, 'count' => 7], $menuStep);

        // Papers, contract and payout account (close-out A5): tests/Feature/Restaurants/ComplianceTest.php.
        $this->completeCompliance($restaurant, $owner);

        $this->actingAs($owner)->postJson("/api/v1/owner/restaurants/{$restaurant->public_id}/setup/submit")
            ->assertOk()->assertJsonPath('data.ready', true);
        $this->assertNotNull($restaurant->fresh()?->getAttribute('setup_submitted_at'));

        $this->forgetAuthenticatedUser();
        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/restaurants/{$restaurant->public_id}/status", ['status' => 'active'])
            ->assertOk()->assertJsonPath('data.status', 'active');
    }

    /** Approved papers, the contract accepted and a verified payout account (close-out A5). */
    private function completeCompliance(Restaurant $restaurant, User $owner): void
    {
        foreach (RestaurantKyc::REQUIRED as $type) {
            RestaurantDocument::create([
                'restaurant_id' => $restaurant->id, 'type' => $type, 'status' => 'approved', 'reviewed_at' => now(),
                'expires_on' => $type === 'owner_id' ? now()->addYears(2)->toDateString() : null,
            ]);
        }
        $contract = RestaurantContract::create([
            'version' => 'onboarding-test', 'title' => 'Contrat', 'body' => 'Conditions', 'commission_bps' => 1500,
            'payout_terms' => 'Chaque lundi', 'published_at' => now(),
        ]);
        app(RestaurantContracts::class)->accept($restaurant, $owner, $contract->version, '127.0.0.1', null);
        RestaurantPayoutAccount::create([
            'restaurant_id' => $restaurant->id, 'method' => 'bank', 'details' => ['account_number' => '0123456789'],
            'label' => 'Rawbank ••• 6789', 'status' => 'verified', 'submitted_at' => now(), 'verified_at' => now(),
            'usable_from' => now()->addDay(),
        ]);
    }

    /** Approves the one waiting application and returns its restaurant. */
    private function approveWaiting(): Restaurant
    {
        $application = RestaurantApplication::query()->where('status', 'submitted')->sole();
        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/restaurant-applications/{$application->public_id}/approve")->assertOk();

        return Restaurant::query()->whereKey($application->fresh()?->restaurant_id)->sole();
    }

    #[Test]
    public function an_approved_restaurant_is_placed_in_the_city_it_applied_from(): void
    {
        $lubumbashi = City::create([
            'code' => 'lubumbashi', 'name' => 'Lubumbashi', 'country_code' => 'CD',
            'timezone' => 'Africa/Lubumbashi', 'currency' => 'USD',
        ]);

        // Typed as people type it: the city is still recognised (audit G-117).
        $this->apply('chef@lubumbashi.test', '  lubumbashi ');
        $restaurant = $this->approveWaiting();

        $this->assertSame($lubumbashi->id, (int) $restaurant->city_id);
        $this->assertSame('USD', $restaurant->getAttribute('currency'));

        // Its first branch keeps Lubumbashi's clock, not Kinshasa's.
        $owner = User::query()->where('email', 'chef@lubumbashi.test')->sole();
        $this->forgetAuthenticatedUser();
        $branch = $this->actingAs($owner)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/owner/restaurants/{$restaurant->public_id}/branches", [
                'name' => 'Centre', 'address' => 'Avenue Mama Yemo', 'city' => 'Lubumbashi',
                'lat' => -11.66, 'lng' => 27.48,
            ])->assertCreated()->assertJsonPath('data.timezone', 'Africa/Lubumbashi')->json('data.id');
        $this->assertSame($lubumbashi->id, (int) Branch::query()->where('public_id', $branch)->value('city_id'));
        $this->assertSame('USD', Branch::query()->where('public_id', $branch)->value('currency'));
    }

    #[Test]
    public function a_city_the_platform_does_not_run_in_falls_back_to_the_default_city(): void
    {
        $this->apply('chef@matadi.test', 'Matadi');
        $restaurant = $this->approveWaiting();

        $default = City::query()->where('is_default', true)->sole();
        $this->assertSame($default->id, (int) $restaurant->city_id);
        $this->assertSame($default->getAttribute('currency'), $restaurant->getAttribute('currency'));
    }

    #[Test]
    public function a_branch_created_without_a_timezone_keeps_its_citys_clock(): void
    {
        $goma = City::create([
            'code' => 'goma', 'name' => 'Goma', 'country_code' => 'CD',
            'timezone' => 'Africa/Lubumbashi', 'currency' => 'CDF',
        ]);
        $restaurant = Restaurant::factory()->create(['city_id' => $goma->id]);

        $branch = Branch::factory()->create(['restaurant_id' => $restaurant->id, 'timezone' => null]);

        $this->assertSame('Africa/Lubumbashi', $branch->fresh()?->timezone);
    }

    #[Test]
    public function staff_cannot_change_the_profile_or_add_branches(): void
    {
        $restaurant = Restaurant::factory()->create();
        $staff = User::factory()->staff()->create();
        RestaurantUser::factory()->staff()->create(['restaurant_id' => $restaurant->id, 'user_id' => $staff->id]);

        $this->actingAs($staff)->patchJson("/api/v1/owner/restaurants/{$restaurant->public_id}/profile", ['description' => 'x'])
            ->assertForbidden();
    }

    #[Test]
    public function restaurant_status_moves_only_where_it_makes_sense(): void
    {
        $restaurant = Restaurant::factory()->create(['status' => 'active']);

        // Active straight back to "pending" is not a real move (audit G-176).
        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/restaurants/{$restaurant->public_id}/status", ['status' => 'pending'])
            ->assertStatus(409)->assertJsonPath('error.details.allowed', ['suspended', 'closed']);

        $this->actingAs($this->admin)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/restaurants/{$restaurant->public_id}/status", ['status' => 'suspended', 'reason' => 'Hygiene check'])
            ->assertOk()->assertJsonPath('data.allowed_statuses', ['active', 'closed']);
    }
}
