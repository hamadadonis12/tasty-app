<?php

declare(strict_types=1);

namespace Tests\Feature\Promotions;

use App\Application\Customers\ServiceabilityService;
use App\Models\AdBanner;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\City;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneCell;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * Promoted banners in the customer app (owner request, like HungerStation):
 * managed in the console, shown where they apply, seen and tapped counted.
 */
final class AdBannerTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Storage::fake('menu_images');
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-12-03 09:00:00', 'UTC'));
        $this->buildShop();
        $this->admin = User::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function picture(int $width = 1600, int $height = 800): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);
        $path = tempnam(sys_get_temp_dir(), 'banner').'.jpg';
        imagejpeg($image, $path);

        return new UploadedFile($path, 'banner.jpg', 'image/jpeg', null, true);
    }

    /** @param array<string, mixed> $overrides */
    private function create(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->admin)->post('/api/v1/admin/ads', $overrides + [
            'title' => 'Burger week at Burger Lab',
            'placement' => 'home_carousel',
            'target_type' => 'restaurant',
            'target_restaurant_id' => $this->restaurant->public_id,
            'starts_at' => '2026-12-01T00:00:00Z',
            'ends_at' => '2026-12-31T00:00:00Z',
            'position' => 1,
            'image' => $this->picture(),
        ], ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()]);
    }

    private function ads(): TestResponse
    {
        return $this->getJson('/api/v1/customer/ads?lat='.self::HOME[0].'&lng='.self::HOME[1])->assertOk();
    }

    #[Test]
    public function an_administrator_creates_edits_pauses_and_deletes_a_banner(): void
    {
        $id = $this->create()->assertCreated()
            ->assertJsonPath('data.image_sizes.0.width', 1200)
            ->assertJsonPath('data.image_sizes.0.height', 600)
            ->assertJsonPath('data.target.restaurant_name', 'Burger Lab')
            ->assertJsonPath('data.running', true)
            ->json('data.id');

        $this->ads()
            ->assertJsonCount(1, 'data.home_carousel')
            ->assertJsonPath('data.home_carousel.0.id', $id)
            ->assertJsonPath('data.home_carousel.0.title', 'Burger week at Burger Lab')
            ->assertJsonPath('data.home_carousel.0.target.type', 'restaurant')
            ->assertJsonPath('data.home_carousel.0.target.branch_id', $this->branch->public_id)
            ->assertJsonPath('data.home_carousel.0.restaurant.name', 'Burger Lab');

        $this->actingAs($this->admin)->patchJson("/api/v1/admin/ads/{$id}", ['title' => 'Burger fortnight', 'position' => 3])
            ->assertOk()->assertJsonPath('data.title', 'Burger fortnight')->assertJsonPath('data.position', 3);

        // Paused: gone from the app at once (the cache is emptied).
        $this->actingAs($this->admin)->patchJson("/api/v1/admin/ads/{$id}", ['active' => false])
            ->assertOk()->assertJsonPath('data.running', false);
        $this->ads()->assertJsonCount(0, 'data.home_carousel');
        $this->actingAs($this->admin)->patchJson("/api/v1/admin/ads/{$id}", ['active' => true])->assertOk();
        $this->ads()->assertJsonCount(1, 'data.home_carousel');

        // A new picture replaces the old files.
        $old = AdBanner::where('public_id', $id)->value('image_path');
        $this->actingAs($this->admin)->post("/api/v1/admin/ads/{$id}/image", ['image' => $this->picture(2000, 1000)], ['Accept' => 'application/json'])->assertOk();
        Storage::disk('menu_images')->assertMissing((string) $old);

        $this->actingAs($this->admin)->deleteJson("/api/v1/admin/ads/{$id}")->assertNoContent();
        $this->assertSame(0, AdBanner::count());
        $this->assertSame([], Storage::disk('menu_images')->allFiles());

        $this->assertSame(
            ['ad_banner.created', 'ad_banner.deleted', 'ad_banner.image_replaced', 'ad_banner.paused', 'ad_banner.resumed', 'ad_banner.updated'],
            AuditLog::where('action', 'like', 'ad_banner.%')->distinct()->orderBy('action')->pluck('action')->all(),
        );
    }

    #[Test]
    public function a_double_click_on_create_makes_one_banner(): void
    {
        // The same form sent twice with its picture: the second answer is the first banner.
        $key = (string) Str::uuid();
        $picture = $this->picture();
        $send = fn (): TestResponse => $this->actingAs($this->admin)->post('/api/v1/admin/ads', [
            'title' => 'Burger week at Burger Lab',
            'placement' => 'home_carousel',
            'target_type' => 'restaurant',
            'target_restaurant_id' => $this->restaurant->public_id,
            'starts_at' => '2026-12-01T00:00:00Z',
            'image' => $picture,
        ], ['Accept' => 'application/json', 'Content-Type' => 'multipart/form-data; boundary=x', 'Idempotency-Key' => $key]);

        $first = $send()->assertCreated()->json('data.id');
        $this->assertSame($first, $send()->assertSuccessful()->json('data.id'));
        $this->assertSame(1, AdBanner::count());
    }

    #[Test]
    public function the_console_gets_what_the_form_chooses_from(): void
    {
        $this->actingAs($this->admin)->getJson('/api/v1/admin/ads')->assertOk()
            ->assertJsonPath('meta.app_paths.0', '/rewards')
            ->assertJsonPath('meta.image.min_width', 800)
            ->assertJsonPath('meta.restaurants.0.name', 'Burger Lab')
            ->assertJsonPath('meta.cuisines.0.code', 'congolese')
            ->assertJsonPath('meta.cities.0.name', 'Kinshasa');

        $this->actingAs($this->admin)->getJson("/api/v1/admin/ads/dishes?restaurant_id={$this->restaurant->public_id}")->assertOk()
            ->assertJsonPath('data.0.id', $this->dish->public_id)
            ->assertJsonPath('data.0.name', 'Lab Classic');
    }

    #[Test]
    public function the_form_is_checked(): void
    {
        // A carousel banner needs a picture, and the right shape of picture.
        $this->create(['image' => null])->assertStatus(422);
        $this->create(['image' => $this->picture(500, 250)])->assertStatus(422);
        // The end after the start.
        $this->create(['ends_at' => '2026-11-01T00:00:00Z'])->assertStatus(422);
        // A target that exists and fits the type.
        $this->create(['target_restaurant_id' => (string) Str::uuid()])->assertStatus(422);
        $this->create(['target_type' => 'dish', 'target_item_id' => (string) Str::uuid()])->assertStatus(422);
        $this->create(['target_type' => 'cuisine', 'target_cuisine' => 'martian'])->assertStatus(422);
        $this->create(['target_type' => 'promo_code', 'target_promo_code' => 'no spaces!'])->assertStatus(422);
        $this->create(['target_type' => 'app_link', 'target_app_path' => 'https://example.com'])->assertStatus(422);
        // "Picked for you" is a row of restaurants.
        $this->create(['placement' => 'picked_for_you', 'target_type' => 'cuisine', 'target_cuisine' => 'burgers'])->assertStatus(422);

        $this->assertSame(0, AdBanner::count());
        $this->assertSame([], Storage::disk('menu_images')->allFiles());

        // Each kind of target, once.
        $this->create(['target_type' => 'dish', 'target_item_id' => $this->dish->public_id])->assertCreated()
            ->assertJsonPath('data.target.item_name', 'Lab Classic');
        $this->create(['target_type' => 'cuisine', 'target_cuisine' => 'burgers'])->assertCreated();
        $this->create(['target_type' => 'promo_code', 'target_promo_code' => 'burger-10'])->assertCreated()
            ->assertJsonPath('data.target.promo_code', 'BURGER-10');
        $this->create(['target_type' => 'app_link', 'target_app_path' => '/rewards'])->assertCreated();
        // A "Picked for you" card may go without its own picture.
        $this->create(['placement' => 'picked_for_you', 'image' => null])->assertCreated();
        // So may the one card on the order tracking screen, of any kind.
        $this->create(['placement' => 'order_tracking', 'image' => null, 'target_type' => 'dish', 'target_item_id' => $this->dish->public_id])->assertCreated();

        $ads = $this->ads();
        $this->assertSame(['dish', 'cuisine', 'promo_code', 'app_link'], array_map(
            fn (array $b): string => $b['target']['type'],
            $ads->json('data.home_carousel'),
        ));
        $ads->assertJsonPath('data.home_carousel.0.target.item_name', 'Lab Classic')
            ->assertJsonPath('data.home_carousel.1.target.cuisine_code', 'burgers')
            ->assertJsonPath('data.home_carousel.2.target.promo_code', 'BURGER-10')
            ->assertJsonPath('data.home_carousel.3.target.app_path', '/rewards')
            ->assertJsonPath('data.picked_for_you.0.image_url', null)
            ->assertJsonPath('data.picked_for_you.0.restaurant.id', $this->restaurant->public_id)
            ->assertJsonPath('data.order_tracking.0.target.item_name', 'Lab Classic');
    }

    #[Test]
    public function only_holders_of_the_ads_permission_may_manage_banners(): void
    {
        $narrow = User::factory()->create();
        $narrow->givePermissionTo('admin.restaurant.manage');

        foreach ([
            fn () => $this->actingAs($narrow)->getJson('/api/v1/admin/ads'),
            fn () => $this->actingAs($narrow)->post('/api/v1/admin/ads', ['title' => 'x'], ['Accept' => 'application/json', 'Idempotency-Key' => (string) Str::uuid()]),
        ] as $call) {
            $call()->assertForbidden();
        }

        $id = $this->create()->assertCreated()->json('data.id');
        $this->actingAs($narrow)->patchJson("/api/v1/admin/ads/{$id}", ['active' => false])->assertForbidden();
        $this->actingAs($narrow)->deleteJson("/api/v1/admin/ads/{$id}")->assertForbidden();
        $this->actingAs($this->owner)->getJson('/api/v1/admin/ads')->assertForbidden();
        $this->assertTrue(AdBanner::where('public_id', $id)->value('active'));
    }

    #[Test]
    public function a_banner_shows_only_inside_its_dates(): void
    {
        $this->create(['title' => 'Next week', 'starts_at' => '2026-12-10T00:00:00Z', 'ends_at' => null])->assertCreated();
        $this->create(['title' => 'Last month', 'starts_at' => '2026-11-01T00:00:00Z', 'ends_at' => '2026-11-30T00:00:00Z'])->assertCreated();
        $this->create(['title' => 'Now', 'position' => 2])->assertCreated();
        $this->create(['title' => 'Now, first', 'position' => 0])->assertCreated();

        $this->ads()->assertJsonCount(2, 'data.home_carousel')
            ->assertJsonPath('data.home_carousel.0.title', 'Now, first')
            ->assertJsonPath('data.home_carousel.1.title', 'Now');

        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-12-11 09:00:00', 'UTC'));
        $this->assertSame(['Now, first', 'Next week', 'Now'], array_column($this->ads()->json('data.home_carousel'), 'title'));
    }

    #[Test]
    public function a_banner_shows_only_in_its_city_and_zone_and_where_the_restaurant_delivers(): void
    {
        $goma = City::create([
            'public_id' => (string) Str::uuid(), 'code' => 'goma', 'name' => 'Goma', 'country_code' => 'CD',
            'timezone' => 'Africa/Lubumbashi', 'currency' => 'CDF', 'active' => true, 'is_default' => false,
        ]);
        $kinshasa = City::where('is_default', true)->firstOrFail();
        $cell = app(ServiceabilityService::class)->cellFor(...self::HOME);
        $here = DeliveryZone::factory()->create(['name' => 'Gombe', 'city_id' => $kinshasa->id]);
        DeliveryZoneCell::create(['delivery_zone_id' => $here->id, 'h3_cell' => $cell]);
        $elsewhere = DeliveryZone::factory()->create(['name' => 'Limete', 'city_id' => $kinshasa->id]);

        $this->create(['title' => 'Goma only', 'city_ids' => [$goma->public_id], 'target_type' => 'app_link', 'target_app_path' => '/orders'])->assertCreated();
        $this->create(['title' => 'Kinshasa', 'city_ids' => [$kinshasa->public_id], 'target_type' => 'app_link', 'target_app_path' => '/orders'])->assertCreated();
        $this->create(['title' => 'Gombe zone', 'zone_ids' => [$here->public_id], 'target_type' => 'app_link', 'target_app_path' => '/orders'])->assertCreated();
        $this->create(['title' => 'Limete zone', 'zone_ids' => [$elsewhere->public_id], 'target_type' => 'app_link', 'target_app_path' => '/orders'])->assertCreated();

        // A restaurant far away, in no reach of this customer.
        $far = Restaurant::factory()->create(['name' => 'Far Away']);
        $farBranch = Branch::factory()->create(['restaurant_id' => $far->id, 'lat' => -11.66, 'lng' => 27.48]);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '00:00:00', '23:59:00')->create(['branch_id' => $farBranch->id]);
        }
        $this->create(['title' => 'Far restaurant', 'target_restaurant_id' => $far->public_id])->assertCreated();

        $titles = array_column($this->ads()->json('data.home_carousel'), 'title');
        sort($titles);
        $this->assertSame(['Gombe zone', 'Kinshasa'], $titles);
    }

    #[Test]
    public function seen_and_tapped_are_counted_once_per_viewer_and_shown_in_the_console(): void
    {
        $id = $this->create()->assertCreated()->json('data.id');
        $events = [
            ['banner_id' => $id, 'kind' => 'impression'],
            ['banner_id' => $id, 'kind' => 'impression'],
            ['banner_id' => $id, 'kind' => 'tap'],
            ['banner_id' => (string) Str::uuid(), 'kind' => 'tap'],
        ];

        // A guest, then a signed-in customer.
        $customer = $this->customerUser();
        $this->postJson('/api/v1/customer/ads/events', ['events' => $events])->assertStatus(202)->assertJsonPath('data.counted', 2);
        $this->actingAs($customer)->postJson('/api/v1/customer/ads/events', ['events' => $events])->assertStatus(202)->assertJsonPath('data.counted', 2);
        // The same customer again the same day: the view is not counted twice.
        Carbon::setTestNow(now()->addMinute());
        $this->actingAs($customer)->postJson('/api/v1/customer/ads/events', ['events' => [['banner_id' => $id, 'kind' => 'impression']]])
            ->assertStatus(202)->assertJsonPath('data.counted', 0);

        $row = DB::table('ad_banner_daily_stats')->sole();
        $this->assertSame([2, 2], [(int) $row->impressions, (int) $row->taps]);
        // Counts only: nothing that names the viewer.
        $this->assertSame(['ad_banner_id', 'day', 'impressions', 'taps'], array_keys((array) $row));

        $this->actingAs($this->admin)->getJson('/api/v1/admin/ads')->assertOk()
            ->assertJsonPath('data.0.stats.impressions', 2)
            ->assertJsonPath('data.0.stats.taps', 2)
            ->assertJsonPath('data.0.stats.tap_rate_percent', 100);
        $this->actingAs($this->admin)->getJson("/api/v1/admin/ads/{$id}")->assertOk()
            ->assertJsonPath('data.daily.0.day', '2026-12-03')
            ->assertJsonPath('data.daily.0.impressions', 2);

        // A batch is bounded, and the kinds are fixed.
        $this->postJson('/api/v1/customer/ads/events', ['events' => array_fill(0, 51, ['banner_id' => $id, 'kind' => 'tap'])])->assertStatus(422);
        $this->postJson('/api/v1/customer/ads/events', ['events' => [['banner_id' => $id, 'kind' => 'purchase']]])->assertStatus(422);
    }

    #[Test]
    public function sending_events_is_rate_limited(): void
    {
        $id = $this->create()->assertCreated()->json('data.id');

        for ($i = 0; $i < 12; $i++) {
            $this->postJson('/api/v1/customer/ads/events', ['events' => [['banner_id' => $id, 'kind' => 'tap']]])->assertStatus(202);
        }
        $this->postJson('/api/v1/customer/ads/events', ['events' => [['banner_id' => $id, 'kind' => 'tap']]])->assertStatus(429);
    }
}
