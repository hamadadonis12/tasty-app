<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Application\Customers\CatalogueCache;
use App\Domain\Orders\OrderStatus;
use App\Models\Branch;
use App\Models\Cuisine;
use App\Models\Customer;
use App\Models\District;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderRating;
use App\Models\RestaurantUser;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * Cuisines, tags, districts and ratings as real data (audit G-111).
 */
final class CatalogueAndRatingsTest extends TestCase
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

    private function listing(): TestResponse
    {
        app(CatalogueCache::class)->bump();

        return $this->getJson('/api/v1/customer/restaurants?lat='.self::HOME[0].'&lng='.self::HOME[1])->assertOk();
    }

    #[Test]
    public function admins_keep_the_lists_and_owners_choose_from_them(): void
    {
        $this->actingAs($this->admin)->postJson('/api/v1/admin/catalogue/cuisines', ['name_en' => 'Ethiopian', 'name_fr' => 'Éthiopienne'])
            ->assertCreated()->assertJsonPath('data.code', 'ethiopian');

        $this->actingAs($this->owner)->putJson("/api/v1/owner/restaurants/{$this->restaurant->public_id}/profile", [
            'cuisines' => ['ethiopian', 'grill'], 'tags' => ['late-night'],
        ])->assertOk()->assertJsonPath('data.cuisines.0.code', 'congolese')->assertJsonPath('data.cuisines.0.selected', false);

        $this->listing()
            ->assertJsonPath('data.restaurants.0.cuisines.0.code', 'grill')
            ->assertJsonPath('data.restaurants.0.cuisines.1.name', 'Ethiopian')
            ->assertJsonPath('data.restaurants.0.tags.0.name', 'Late night');

        // In French, the French name.
        app(CatalogueCache::class)->bump();
        $this->getJson('/api/v1/customer/catalogue/filters', ['Accept-Language' => 'fr'])
            ->assertOk()->assertJsonPath('data.cuisines.1.name', 'Grillades');

        // Lingala and Swahili get their own name (shipped with the list).
        $this->getJson('/api/v1/customer/catalogue/filters', ['Accept-Language' => 'ln'])
            ->assertOk()->assertJsonPath('data.cuisines.1.name', 'Ya kotumba');
        $this->getJson('/api/v1/customer/catalogue/filters', ['Accept-Language' => 'sw'])
            ->assertOk()->assertJsonPath('data.cuisines.1.name', 'Choma');

        // A name an administrator left empty in Tshiluba falls back to
        // French, as every untranslated sentence does.
        DB::table('cuisines')->where('code', 'grill')->update(['name_lua' => null]);
        app(CatalogueCache::class)->bump();
        $this->getJson('/api/v1/customer/catalogue/filters', ['Accept-Language' => 'lua'])
            ->assertOk()->assertJsonPath('data.cuisines.1.name', 'Grillades');
    }

    #[Test]
    public function the_cached_restaurant_list_is_kept_per_language(): void
    {
        $this->actingAs($this->owner)->putJson("/api/v1/owner/restaurants/{$this->restaurant->public_id}/profile", [
            'cuisines' => ['grill'], 'tags' => ['late-night'],
        ])->assertOk();
        $url = '/api/v1/customer/restaurants?lat='.self::HOME[0].'&lng='.self::HOME[1];

        // The English answer is cached; a French reader must not be served it.
        $this->getJson($url, ['Accept-Language' => 'en'])->assertOk()
            ->assertJsonPath('data.restaurants.0.cuisines.0.name', 'Grill');
        $this->getJson($url, ['Accept-Language' => 'fr'])->assertOk()
            ->assertJsonPath('data.restaurants.0.cuisines.0.name', 'Grillades');
        $this->getJson($url, ['Accept-Language' => 'en'])->assertOk()
            ->assertJsonPath('data.restaurants.0.cuisines.0.name', 'Grill');
    }

    #[Test]
    public function an_owner_cannot_pick_codes_that_do_not_exist_or_too_many(): void
    {
        $this->actingAs($this->owner)->putJson("/api/v1/owner/restaurants/{$this->restaurant->public_id}/profile", [
            'cuisines' => ['made-up'], 'tags' => [],
        ])->assertStatus(422);

        $this->actingAs($this->owner)->putJson("/api/v1/owner/restaurants/{$this->restaurant->public_id}/profile", [
            'cuisines' => ['grill', 'pizza', 'burgers', 'chicken'], 'tags' => [],
        ])->assertStatus(422)
            // In plain words (staging report, S14).
            ->assertJsonPath('error.details.cuisines.0', 'Choose at most 3 cuisines.');

        // A switched-off cuisine is no longer offered.
        Cuisine::where('code', 'grill')->update(['active' => false]);
        $this->actingAs($this->owner)->putJson("/api/v1/owner/restaurants/{$this->restaurant->public_id}/profile", [
            'cuisines' => ['grill'], 'tags' => [],
        ])->assertStatus(422);

        // Another restaurant's owner sees nothing.
        $this->actingAs(User::factory()->owner()->create())
            ->getJson("/api/v1/owner/restaurants/{$this->restaurant->public_id}/profile")->assertNotFound();
    }

    #[Test]
    public function a_branch_district_comes_from_its_city_list(): void
    {
        $gombe = District::where('code', 'gombe')->firstOrFail();

        $this->actingAs($this->owner)->putJson("/api/v1/owner/branches/{$this->branch->public_id}/district", ['district_id' => $gombe->public_id])
            ->assertOk();

        $this->listing()->assertJsonPath('data.restaurants.0.district.name', 'Gombe');

        $this->actingAs($this->owner)->putJson("/api/v1/owner/branches/{$this->branch->public_id}/district", ['district_id' => (string) Str::uuid()])
            ->assertStatus(422);
    }

    #[Test]
    public function nobody_has_rated_yet_means_no_rating_not_a_made_up_one(): void
    {
        $this->listing()
            ->assertJsonPath('data.restaurants.0.rating.average', null)
            ->assertJsonPath('data.restaurants.0.rating.count', 0);
    }

    #[Test]
    public function a_customer_rates_a_delivered_order_once_and_averages_follow(): void
    {
        $driver = Driver::factory()->approved()->create();
        $order = $this->deliveredOrder(driver: $driver);
        $user = $this->customerUser();

        $this->actingAs($user)->getJson("/api/v1/customer/orders/{$order->public_id}/rating")
            ->assertOk()->assertJsonPath('data.rateable', true);

        $this->actingAs($user)->postJson("/api/v1/customer/orders/{$order->public_id}/rating", [
            'restaurant_score' => 4, 'driver_score' => 5, 'comment' => '  Hot and fast  ',
        ])->assertCreated()->assertJsonPath('data.comment', 'Hot and fast');

        $this->actingAs($user)->postJson("/api/v1/customer/orders/{$order->public_id}/rating", ['restaurant_score' => 1])
            ->assertStatus(409)->assertJsonPath('error.code', 'RATING_NOT_ALLOWED');

        $second = $this->deliveredOrder(driver: $driver);
        $this->actingAs($user)->postJson("/api/v1/customer/orders/{$second->public_id}/rating", ['restaurant_score' => 5])->assertCreated();

        $this->assertSame(2, $this->restaurant->fresh()->rating_count);
        $this->assertSame(1, $driver->fresh()->rating_count);
        $this->listing()->assertJsonPath('data.restaurants.0.rating.average', 4.5)->assertJsonPath('data.restaurants.0.rating.count', 2);
    }

    #[Test]
    public function the_rating_screen_offers_quick_tags_shows_once_and_feeds_the_restaurant_and_driver(): void
    {
        $driver = Driver::factory()->approved()->create();
        $order = $this->deliveredOrder(driver: $driver);
        $user = $this->customerUser();
        $path = "/api/v1/customer/orders/{$order->public_id}/rating";

        $screen = $this->actingAs($user)->getJson($path)->assertOk()
            ->assertJsonPath('data.prompt', true)
            ->assertJsonPath('data.driver_rateable', true)
            ->assertJsonPath('data.tags.restaurant.0.code', 'tasty')
            ->assertJsonPath('data.tags.restaurant.0.positive', true)
            ->assertJsonPath('data.tags.driver.0.code', 'friendly');
        $this->assertContains('cold', array_column($screen->json('data.tags.restaurant'), 'code'));

        // Shown once on its own: after "seen" it is no longer offered as a
        // prompt, but the order can still be rated.
        $this->actingAs($user)->postJson("{$path}/seen")->assertOk();
        $this->actingAs($user)->getJson($path)->assertOk()
            ->assertJsonPath('data.prompt', false)
            ->assertJsonPath('data.rateable', true);

        $this->actingAs($user)->postJson($path, [
            'restaurant_score' => 2, 'driver_score' => 5,
            'restaurant_tags' => ['cold', 'tasty', 'cold'], 'driver_tags' => ['friendly', 'fast'],
        ])->assertCreated()
            ->assertJsonPath('data.restaurant_tags', ['tasty', 'cold'])
            ->assertJsonPath('data.driver_tags', ['friendly', 'fast']);

        $this->actingAs($user)->getJson($path)->assertOk()->assertJsonPath('data.prompt', false)
            ->assertJsonPath('data.rating.restaurant_tags.1', 'cold');

        // The driver's score shows in their own profile.
        $this->actingAs($driver->user)->getJson('/api/v1/driver/profile')->assertOk()
            ->assertJsonPath('data.rating.average', 5)
            ->assertJsonPath('data.rating.count', 1);

        // The restaurant sees the tags in its reviews.
        $this->actingAs($this->owner)->getJson("/api/v1/owner/restaurants/{$this->restaurant->public_id}/ratings")->assertOk()
            ->assertJsonPath('data.0.tags.1.code', 'cold')
            ->assertJsonPath('data.0.tags.1.label', 'Arrived cold');
    }

    #[Test]
    public function an_unknown_tag_or_a_driver_tag_without_a_driver_is_refused(): void
    {
        $user = $this->customerUser();
        $order = $this->deliveredOrder(driver: Driver::factory()->approved()->create());
        $this->actingAs($user)->postJson("/api/v1/customer/orders/{$order->public_id}/rating", [
            'restaurant_score' => 4, 'restaurant_tags' => ['made_up'],
        ])->assertStatus(422);

        $pickup = Order::factory()->create([
            'branch_id' => $this->branch->id, 'customer_id' => $this->customer->id, 'status' => OrderStatus::Delivered,
            'fulfilment' => 'pickup', 'placed_at' => now()->subHour(), 'delivered_at' => now()->subMinutes(5),
        ]);
        $this->actingAs($user)->getJson("/api/v1/customer/orders/{$pickup->public_id}/rating")->assertOk()
            ->assertJsonPath('data.driver_rateable', false);
        $this->actingAs($user)->postJson("/api/v1/customer/orders/{$pickup->public_id}/rating", [
            'restaurant_score' => 4, 'driver_tags' => ['friendly'],
        ])->assertStatus(422);
    }

    #[Test]
    public function only_a_delivered_order_of_your_own_within_two_weeks_can_be_rated(): void
    {
        $user = $this->customerUser();

        $live = Order::factory()->create(['branch_id' => $this->branch->id, 'customer_id' => $this->customer->id, 'status' => OrderStatus::Accepted]);
        $this->actingAs($user)->postJson("/api/v1/customer/orders/{$live->public_id}/rating", ['restaurant_score' => 3])->assertStatus(409);

        $old = $this->deliveredOrder(['delivered_at' => now()->subDays(20)]);
        $this->actingAs($user)->postJson("/api/v1/customer/orders/{$old->public_id}/rating", ['restaurant_score' => 3])->assertStatus(409);

        $someoneElses = $this->deliveredOrder(customer: Customer::factory()->create(['phone' => '+243850000009']));
        $this->actingAs($user)->postJson("/api/v1/customer/orders/{$someoneElses->public_id}/rating", ['restaurant_score' => 3])->assertNotFound();
    }

    #[Test]
    public function a_moderator_hides_a_rating_and_it_stops_counting(): void
    {
        $order = $this->deliveredOrder();
        $this->actingAs($this->customerUser())->postJson("/api/v1/customer/orders/{$order->public_id}/rating", [
            'restaurant_score' => 1, 'comment' => 'call me on +243 81 000 0000',
        ])->assertCreated();
        $rating = OrderRating::firstOrFail();

        $this->actingAs($this->admin)->postJson("/api/v1/admin/ratings/{$rating->public_id}/moderation", ['status' => 'hidden'])
            ->assertStatus(422);
        $this->actingAs($this->admin)->postJson("/api/v1/admin/ratings/{$rating->public_id}/moderation", [
            'status' => 'hidden', 'moderation_code' => 'personal_information',
        ])->assertOk();

        $this->assertSame(0, $this->restaurant->fresh()->rating_count);
        $this->actingAs($this->owner)->getJson("/api/v1/owner/restaurants/{$this->restaurant->public_id}/ratings")
            ->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($this->admin)->getJson('/api/v1/admin/ratings?status=hidden')
            ->assertOk()->assertJsonPath('data.0.moderation_code', 'personal_information');
    }

    #[Test]
    public function the_restaurant_chooses_how_the_app_shows_it_while_closed_or_busy(): void
    {
        $url = "/api/v1/owner/restaurants/{$this->restaurant->public_id}";

        // Until it chooses, the message at the top, as the app always showed.
        $this->actingAs($this->owner)->getJson("{$url}/profile")->assertOk()
            ->assertJsonPath('data.status_look', ['closed' => 'banner', 'busy' => 'banner']);
        $this->listing()->assertJsonPath('data.restaurants.0.status_look', ['closed' => 'banner', 'busy' => 'banner']);

        $this->actingAs($this->owner)->putJson("{$url}/status-look", ['closed' => 'greyed', 'busy' => 'badge'])->assertOk()
            ->assertJsonPath('data.status_look', ['closed' => 'greyed', 'busy' => 'badge']);

        $this->actingAs($this->owner)->getJson("{$url}/profile")->assertJsonPath('data.status_look.closed', 'greyed');
        $this->listing()->assertJsonPath('data.restaurants.0.status_look', ['closed' => 'greyed', 'busy' => 'badge']);
        $this->getJson('/api/v1/customer/branches/'.$this->branch->public_id.'/menu?lat='.self::HOME[0].'&lng='.self::HOME[1])
            ->assertOk()->assertJsonPath('data.restaurant.status_look', ['closed' => 'greyed', 'busy' => 'badge']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'restaurant.status_look_set']);

        // Only the two styles of each; staff without the menu right cannot change it.
        $this->actingAs($this->owner)->putJson("{$url}/status-look", ['closed' => 'hidden', 'busy' => 'badge'])->assertStatus(422);
        $this->actingAs($this->owner)->putJson("{$url}/status-look", ['closed' => 'banner'])->assertStatus(422);
        $staff = User::factory()->staff()->create();
        RestaurantUser::factory()->staff()->create(['restaurant_id' => $this->restaurant->id, 'user_id' => $staff->id]);
        $this->actingAs($staff)->putJson("{$url}/status-look", ['closed' => 'banner', 'busy' => 'banner'])->assertForbidden();
        $this->assertSame('greyed', $this->restaurant->fresh()->getAttribute('closed_look'));
    }

    #[Test]
    public function staff_kept_to_one_branch_see_only_its_branch_and_its_reviews(): void
    {
        // Review L4: the profile listed every branch and every review.
        $limete = Branch::factory()->create(['restaurant_id' => $this->restaurant->id, 'name' => 'Limete']);
        $user = $this->customerUser();

        $here = $this->deliveredOrder();
        $this->actingAs($user)->postJson("/api/v1/customer/orders/{$here->public_id}/rating", ['restaurant_score' => 5, 'comment' => 'Gombe was great'])->assertCreated();
        $there = $this->deliveredOrder(['branch_id' => $limete->id]);
        $this->actingAs($user)->postJson("/api/v1/customer/orders/{$there->public_id}/rating", ['restaurant_score' => 1, 'comment' => 'Limete was cold'])->assertCreated();

        $staff = User::factory()->staff()->create();
        RestaurantUser::factory()->staff()->create(['restaurant_id' => $this->restaurant->id, 'user_id' => $staff->id])
            ->branches()->attach($this->branch->id);

        $profile = $this->actingAs($staff)->getJson("/api/v1/owner/restaurants/{$this->restaurant->public_id}/profile")->assertOk();
        $this->assertSame(['Gombe'], collect($profile->json('data.branches'))->pluck('name')->all());
        $this->assertSame(1, $profile->json('data.rating.count'));

        $ratings = $this->actingAs($staff)->getJson("/api/v1/owner/restaurants/{$this->restaurant->public_id}/ratings")->assertOk();
        $this->assertSame(['Gombe was great'], collect($ratings->json('data'))->pluck('comment')->all());
        $this->assertSame(1, $ratings->json('meta.summary.count'));
        $this->assertStringNotContainsString($limete->public_id, (string) $profile->getContent());
        $this->assertStringNotContainsString('Limete was cold', (string) $ratings->getContent());

        // The owner still sees the whole restaurant.
        $this->actingAs($this->owner)->getJson("/api/v1/owner/restaurants/{$this->restaurant->public_id}/ratings")
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.summary.count', 2);
    }
}
