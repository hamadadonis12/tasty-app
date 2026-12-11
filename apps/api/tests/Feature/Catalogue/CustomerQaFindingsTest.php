<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Application\Accounts\OtpService;
use App\Domain\Orders\OrderStatus;
use App\Domain\Providers\H3Index;
use App\Http\Api\V1\Resources\CustomerOrderResource;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Cuisine;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneCell;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\Tag;
use App\Support\SearchText;
use Database\Seeders\DemoSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * What the outside tester found on the staging customer app (QA sheet,
 * 1.1.0 build 11), checked against the API.
 */
final class CustomerQaFindingsTest extends TestCase
{
    use RefreshDatabase;

    private const GOMBE = [-4.3167, 15.3000];

    private const BRAZZAVILLE = [-4.2634, 15.2429];

    private Branch $shawarma;

    private Branch $crepes;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-11 10:00:00', 'UTC'));

        $this->shawarma = $this->storefront("Shawar'Mama", ['Sandwiches' => ['Sandwich shawarma poulet']], ['lebanese'], ['cheap-eats']);
        $this->crepes = $this->storefront('Chocolate Sarayi', ['Crepes' => ['Crêpe au chocolat'], 'Waffles' => ['Gaufre spéciale']], ['desserts'], ['date-night']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /**
     * A restaurant in Gombe, open all day, with its menu, cuisines and tags,
     * and a delivery zone around it on the Kinshasa side of the river.
     *
     * @param  array<string, list<string>>  $menu
     * @param  list<string>  $cuisines
     * @param  list<string>  $tags
     */
    private function storefront(string $name, array $menu, array $cuisines, array $tags): Branch
    {
        $h3 = app(H3Index::class);
        $resolution = (int) config('dispatch.h3.resolution');
        $zone = DeliveryZone::create(['name' => $name, 'active' => true]);
        foreach ($h3->gridDisk($h3->latLngToCell(self::GOMBE[0], self::GOMBE[1], $resolution), 3) as $cell) {
            DeliveryZoneCell::create(['delivery_zone_id' => $zone->id, 'h3_cell' => $cell]);
        }

        $restaurant = Restaurant::factory()->create(['name' => $name]);
        $branch = Branch::factory()->create([
            'restaurant_id' => $restaurant->id,
            'delivery_zone_id' => $zone->id,
            'lat' => self::GOMBE[0],
            'lng' => self::GOMBE[1],
            'timezone' => 'Africa/Kinshasa',
        ]);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '23:00:00')->create(['branch_id' => $branch->id]);
        }

        foreach ($menu as $section => $dishes) {
            $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id, 'name' => $section]);
            foreach ($dishes as $dish) {
                MenuItem::factory()->create(['menu_category_id' => $category->id, 'name' => $dish, 'description' => '']);
            }
        }

        $restaurant->cuisines()->sync(array_map(fn (string $code): int => (int) (Cuisine::where('code', $code)->value('id') ?? Cuisine::factory()->create(['code' => $code])->id), $cuisines));
        $restaurant->tags()->sync(array_map(fn (string $code): int => (int) (Tag::where('code', $code)->value('id') ?? Tag::factory()->create(['code' => $code])->id), $tags));

        return $branch;
    }

    /** @return array{restaurants: list<string>, dishes: list<string>} */
    private function search(string $q, array $point = self::GOMBE): array
    {
        $data = $this->getJson('/api/v1/customer/search?'.http_build_query(['q' => $q, 'lat' => $point[0], 'lng' => $point[1]]))
            ->assertOk()->json('data');

        return [
            'restaurants' => array_column($data['restaurants'], 'name'),
            'dishes' => array_column($data['dishes'], 'name'),
        ];
    }

    // --- TL-045: search misses obvious words --------------------------------

    #[Test]
    public function search_forgives_apostrophes_accents_plurals_and_case(): void
    {
        // The placeholder's own examples.
        $this->assertSame(["Shawar'Mama"], $this->search('shawarma')['restaurants']);
        $this->assertContains('Sandwich shawarma poulet', $this->search('shawarma')['dishes']);
        $this->assertSame(['Crêpe au chocolat'], $this->search('crêpes')['dishes']);
        $this->assertSame(['Crêpe au chocolat'], $this->search('CREPE')['dishes']);
        $this->assertSame(['Gaufre spéciale'], $this->search('gaufre speciale')['dishes']);
        // A section name finds its dishes: "waffles" is where the gaufre is.
        $this->assertSame(['Gaufre spéciale'], $this->search('waffle')['dishes']);
        // Part of a word.
        $this->assertSame(["Shawar'Mama"], $this->search('shawar')['restaurants']);
    }

    #[Test]
    public function search_finds_restaurants_by_cuisine_and_mood_in_either_language(): void
    {
        $this->assertSame(['Chocolate Sarayi'], $this->search('desserts')['restaurants']);
        // The tag's code is "cheap-eats"; typed with a space.
        $this->assertSame(["Shawar'Mama"], $this->search('cheap eats')['restaurants']);
        $this->assertSame(['Chocolate Sarayi'], $this->search('date night')['restaurants']);
        $this->assertSame([], $this->search('pizza')['restaurants']);
    }

    #[Test]
    public function only_punctuation_finds_nothing_rather_than_everything(): void
    {
        $this->assertSame(['restaurants' => [], 'dishes' => []], $this->search("''"));
        $this->assertSame([], $this->search('%_')['dishes']);
    }

    #[Test]
    public function the_search_words_are_brought_to_a_plain_form(): void
    {
        $this->assertSame(['crepe'], SearchText::words('Crêpes'));
        $this->assertSame(['cheap', 'eat'], SearchText::words('Cheap-eats'));
        $this->assertSame(['bus'], SearchText::words('bus'));
        $this->assertSame('shawarmama', SearchText::compact("Shawar'Mama"));
        $this->assertSame('boeufriz', SearchText::compact('bœuf riz'));
        $this->assertTrue(SearchText::matches("Shawar'Mama", SearchText::words('shawarma')));
        $this->assertFalse(SearchText::matches('Burger Lab', []));
    }

    // --- TL-024 / TL-044: categories and moods ------------------------------

    #[Test]
    public function the_listing_carries_the_cuisine_and_tag_codes_the_app_filters_on(): void
    {
        $restaurants = collect($this->getJson('/api/v1/customer/restaurants?lat='.self::GOMBE[0].'&lng='.self::GOMBE[1])
            ->assertOk()->json('data.restaurants'))->keyBy('name');

        $this->assertSame(['lebanese'], array_column($restaurants["Shawar'Mama"]['cuisines'], 'code'));
        $this->assertSame(['date-night'], array_column($restaurants['Chocolate Sarayi']['tags'], 'code'));
    }

    #[Test]
    public function the_reference_lists_hold_every_category_and_mood_the_app_offers(): void
    {
        $this->seed(ReferenceDataSeeder::class);

        // Home circles, Explore tiles and Find My Craving moods
        // (apps/customer: immersive_home_screen, explore_categories_screen,
        // find_my_craving_screen, smart_search_screen).
        foreach (['burgers', 'shawarma', 'salads', 'desserts', 'crepes', 'congolese', 'pizza', 'cafe', 'italian', 'asian'] as $code) {
            $this->assertTrue(Cuisine::where('code', $code)->exists(), "Cuisine {$code} is missing.");
        }
        foreach (['healthy', 'late-night', 'spicy', 'comfort', 'cheap-eats', 'date-night', 'local-favourite'] as $code) {
            $this->assertTrue(Tag::where('code', $code)->exists(), "Tag {$code} is missing.");
        }
    }

    #[Test]
    public function the_demo_seeder_links_every_storefront_and_keeps_out_of_brazzaville(): void
    {
        config(['demo.password' => 'long-enough-demo-pass']);
        $this->seed(DemoSeeder::class);

        $demo = Restaurant::whereIn('slug', ['burger-lab', 'shawarmama', 'nice-cream', 'chocolate-sarayi'])->with(['cuisines', 'tags'])->get();
        $this->assertCount(4, $demo);
        foreach ($demo as $restaurant) {
            $this->assertNotEmpty($restaurant->cuisines, "{$restaurant->name} has no cuisine.");
            $this->assertNotEmpty($restaurant->tags, "{$restaurant->name} has no mood.");
            $this->assertStringNotContainsString(' — ', (string) $restaurant->description);
        }
        $this->assertSame(0, MenuItem::where('description', 'like', '% — %')->count(), 'A placeholder dish description is left.');

        $gombe = $this->getJson('/api/v1/customer/restaurants?lat='.self::GOMBE[0].'&lng='.self::GOMBE[1])->assertOk();
        $codes = collect($gombe->json('data.restaurants'))->flatMap(fn (array $r): array => [...array_column($r['cuisines'], 'code'), ...array_column($r['tags'], 'code')])->unique();
        // Home's circles each find somebody.
        foreach (['burgers', 'shawarma', 'salads', 'desserts', 'crepes', 'cafe', 'spicy', 'comfort', 'cheap-eats', 'date-night', 'late-night'] as $code) {
            $this->assertTrue($codes->contains($code), "No demo restaurant near Gombe for {$code}.");
        }
        $this->assertNotNull($gombe->json('data.restaurants.0.district'));

        // Across the river (QA TL-046): nobody delivers there yet.
        $this->getJson('/api/v1/customer/restaurants?lat='.self::BRAZZAVILLE[0].'&lng='.self::BRAZZAVILLE[1])
            ->assertOk()->assertJsonCount(0, 'data.restaurants');
        $this->getJson('/api/v1/customer/serviceability?lat='.self::BRAZZAVILLE[0].'&lng='.self::BRAZZAVILLE[1])
            ->assertOk()->assertJsonPath('data.serviceable', false);
    }

    // --- TL-046: the chosen place decides the restaurants -------------------

    #[Test]
    public function a_point_outside_every_zone_gets_no_restaurants(): void
    {
        $this->getJson('/api/v1/customer/restaurants?lat='.self::GOMBE[0].'&lng='.self::GOMBE[1])
            ->assertOk()->assertJsonCount(2, 'data.restaurants');

        $this->getJson('/api/v1/customer/restaurants?lat='.self::BRAZZAVILLE[0].'&lng='.self::BRAZZAVILLE[1])
            ->assertOk()->assertJsonCount(0, 'data.restaurants');
        $this->assertSame([], $this->search('shawarma', self::BRAZZAVILLE)['restaurants']);
    }

    #[Test]
    public function an_unzoned_branch_in_gombe_would_reach_brazzaville_which_is_why_zones_are_drawn(): void
    {
        // Why the staging build showed Kinshasa restaurants in Brazzaville:
        // a branch with no zone serves every cell within the unzoned reach,
        // and central Brazzaville is inside it.
        $this->shawarma->forceFill(['delivery_zone_id' => null])->save();

        $this->getJson('/api/v1/customer/restaurants?lat='.self::BRAZZAVILLE[0].'&lng='.self::BRAZZAVILLE[1])
            ->assertOk()->assertJsonPath('data.restaurants.0.name', "Shawar'Mama");
    }

    // --- TL-029: what the restaurant page shows -----------------------------

    #[Test]
    public function the_menu_sends_phone_hours_time_zone_fees_and_cuisines(): void
    {
        $this->shawarma->forceFill(['public_phone' => '+243 82 000 0001', 'contact_phone' => '+243 99 999 9999'])->save();

        $menu = $this->getJson('/api/v1/customer/branches/'.$this->shawarma->public_id.'/menu?lat='.self::GOMBE[0].'&lng='.self::GOMBE[1])
            ->assertOk()
            ->assertJsonPath('data.branch.phone', '+243 82 000 0001')
            ->assertJsonPath('data.branch.timezone', 'Africa/Kinshasa')
            ->assertJsonPath('data.branch.opening_hours.0', ['day' => 1, 'opens' => '08:00', 'closes' => '23:00'])
            ->assertJsonPath('data.branch.opening_hours.6.day', 7)
            ->assertJsonPath('data.branch.state.code', 'open')
            ->assertJsonPath('data.restaurant.cuisines.0.code', 'lebanese');

        $this->assertSame((int) config('orders.delivery_fee_base_centimes'), $menu->json('data.branch.delivery_fee_from_centimes'));
        $this->assertArrayHasKey('minimum_order_centimes', $menu->json('data.branch'));
        // The operations number is never on the storefront.
        $this->assertStringNotContainsString('999 9999', (string) $menu->getContent());

        // No public number set: none shown.
        $this->getJson('/api/v1/customer/branches/'.$this->crepes->public_id.'/menu?lat='.self::GOMBE[0].'&lng='.self::GOMBE[1])
            ->assertOk()->assertJsonPath('data.branch.phone', null);
    }

    // --- TL-058: the total includes the tip ---------------------------------

    #[Test]
    public function the_receipt_totals_carry_the_tip_and_the_amount_to_pay(): void
    {
        $order = Order::factory()->create([
            'branch_id' => $this->shawarma->id,
            'subtotal_centimes' => 3_780_000,
            'delivery_fee_centimes' => 250_000,
            'total_centimes' => 3_930_000,
            'tip_centimes' => 100_000,
            'tip_source' => 'checkout',
        ]);

        $receipt = CustomerOrderResource::make($order->fresh() ?? $order);

        $this->assertSame(100_000, $receipt['totals']['tip_centimes']);
        $this->assertSame(4_030_000, $receipt['totals']['amount_due_centimes']);
        $this->assertSame($receipt['amount_due_centimes'], $receipt['totals']['amount_due_centimes']);
    }

    // --- TL-052: the chosen time is the time shown --------------------------

    #[Test]
    public function an_order_for_later_carries_its_time_on_the_restaurants_clock(): void
    {
        // 13:00 in Kinshasa (UTC+1) is 12:00 UTC.
        $order = Order::factory()->create([
            'branch_id' => $this->shawarma->id,
            'status' => OrderStatus::Scheduled,
            'scheduled_for' => Carbon::parse('2026-12-11 12:00:00', 'UTC'),
        ]);

        $summary = CustomerOrderResource::summary($order->fresh() ?? $order);

        $this->assertSame(['date' => '2026-12-11', 'time' => '13:00', 'timezone' => 'Africa/Kinshasa'], $summary['scheduled_local']);
        $this->assertNull(CustomerOrderResource::summary(Order::factory()->create(['branch_id' => $this->shawarma->id]))['scheduled_local']);
    }

    #[Test]
    public function slots_are_in_the_future_on_the_restaurants_clock_and_say_its_offset(): void
    {
        $slots = $this->getJson('/api/v1/customer/branches/'.$this->shawarma->public_id.'/slots?lat='.self::GOMBE[0].'&lng='.self::GOMBE[1])
            ->assertOk()
            ->assertJsonPath('data.timezone', 'Africa/Kinshasa')
            ->assertJsonPath('data.utc_offset_minutes', 60);

        $first = $slots->json('data.days.0.slots.0');
        // Now is 11:00 in Kinshasa; nothing earlier is offered, and the
        // label is the same instant on the restaurant's clock.
        $this->assertTrue(Carbon::parse($first['starts_at'])->isFuture());
        $this->assertSame(Carbon::parse($first['starts_at'])->setTimezone('Africa/Kinshasa')->format('H:i'), $first['local_time']);
        $this->assertGreaterThan(1, count($slots->json('data.days')), 'Only today is offered.');
    }

    // --- TL-059: the sign-in code is never shown in production ---------------

    #[Test]
    public function production_refuses_to_start_with_a_sign_in_shortcut_switched_on(): void
    {
        try {
            app()->detectEnvironment(fn () => 'production');

            config(['otp.expose_in_responses' => false, 'otp.demo_accept_any_code' => false]);
            OtpService::refuseUnsafeProductionSettings();

            foreach (['otp.expose_in_responses', 'otp.demo_accept_any_code'] as $flag) {
                config(['otp.expose_in_responses' => false, 'otp.demo_accept_any_code' => false, $flag => true]);
                try {
                    OtpService::refuseUnsafeProductionSettings();
                    $this->fail("Production started with {$flag} on.");
                } catch (\RuntimeException $e) {
                    $this->assertStringContainsString('must be false in production', $e->getMessage());
                }
            }

            // Staging may (its builds are internal); production may not.
            app()->detectEnvironment(fn () => 'staging');
            config(['otp.expose_in_responses' => true]);
            OtpService::refuseUnsafeProductionSettings();
        } finally {
            app()->detectEnvironment(fn () => 'testing');
        }
    }
}
