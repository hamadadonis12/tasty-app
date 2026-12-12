<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Application\Customers\CatalogueCache;
use App\Application\Money\ExchangeRates;
use App\Domain\Shared\Currency;
use App\Models\City;
use App\Models\DiscountCode;
use App\Models\Promotion;
use App\Models\Restaurant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * The offer label on each restaurant row and in the menu header
 * (HungerStation plan F4): built from the discount codes tied to the
 * restaurant, with every limit said, and nothing when there are none.
 */
final class RestaurantOffersTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-11 10:00:00', 'UTC'));
        $this->buildShop();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function listing(string $language = 'en'): TestResponse
    {
        return $this->getJson('/api/v1/customer/restaurants?lat='.self::HOME[0].'&lng='.self::HOME[1], ['Accept-Language' => $language])
            ->assertOk();
    }

    private function menu(string $language = 'en'): TestResponse
    {
        return $this->getJson("/api/v1/customer/branches/{$this->branch->public_id}/menu?lat=".self::HOME[0].'&lng='.self::HOME[1], ['Accept-Language' => $language])
            ->assertOk();
    }

    /** @param array<string, mixed> $overrides */
    private function code(array $overrides = []): DiscountCode
    {
        return DiscountCode::create($overrides + [
            'code' => 'BURGER20', 'kind' => 'percent', 'percent_bps' => 2000, 'currency' => 'CDF',
            'starts_at' => now()->subDay(), 'max_uses_per_customer' => 1, 'active' => true,
            'advertised' => true, 'restaurant_id' => $this->restaurant->id,
        ]);
    }

    #[Test]
    public function a_restaurant_with_no_codes_has_no_offers(): void
    {
        // An Explore placement is where a restaurant appears, not money off.
        Promotion::create([
            'restaurant_id' => $this->restaurant->id, 'placement' => 'explore_featured',
            'starts_at' => now()->subDay(), 'state' => 'active',
        ]);

        $this->listing()->assertJsonPath('data.restaurants.0.offers', []);
        $this->menu()->assertJsonPath('data.restaurant.offers', []);
    }

    #[Test]
    public function a_code_tied_to_the_restaurant_is_its_offer_with_every_limit(): void
    {
        $code = $this->code([
            'min_subtotal_minor' => 1000000, 'max_discount_minor' => 500000, 'max_uses_total' => 100,
            'ends_at' => Carbon::parse('2026-12-31 22:59:00', 'UTC'),
        ]);

        $expected = [
            'label' => '20% off',
            'kind' => 'percent_off',
            'conditions' => [
                'Use the code BURGER20 at checkout.',
                'On orders of 10 000 FC or more.',
                'Up to 5 000 FC off.',
                'On the food only: delivery is still charged.',
                'Once per customer.',
                'While uses last.',
                // The branch's own clock: Kinshasa is an hour ahead of UTC.
                'Until 31/12/2026 23:59.',
            ],
            // The same code as figures, for the Offers screen and its badges.
            'id' => $code->public_id,
            'code' => 'BURGER20',
            'percent_bps' => 2000,
            'amount_minor' => 0,
            'currency' => 'CDF',
            'min_subtotal_minor' => 1000000,
            'max_discount_minor' => 500000,
            'first_order_only' => false,
            'ends_at' => '2026-12-31T22:59:00+00:00',
            // 20% of a typical 20 000 FC bag is 4 000 FC, under the cap.
            'saving_bps' => 2000,
        ];

        $this->listing()->assertJsonPath('data.restaurants.0.offers', [$expected]);
        $this->menu()->assertJsonPath('data.restaurant.offers', [$expected]);

        // Worded in the language asked for.
        $this->listing('fr')
            ->assertJsonPath('data.restaurants.0.offers.0.label', '20 % de réduction')
            ->assertJsonPath('data.restaurants.0.offers.0.conditions.0', 'Saisissez le code BURGER20 au moment de payer.');
        $this->menu('ln')->assertJsonPath('data.restaurant.offers.0.label', '20 % ya réduction');
        $this->menu('kg')->assertJsonPath('data.restaurant.offers.0.conditions.6', 'Tii na 31/12/2026 23:59.');
    }

    #[Test]
    public function a_fixed_amount_says_the_amount_and_open_codes_come_before_first_order_ones(): void
    {
        $this->code(['code' => 'FIRSTMEAL', 'kind' => 'fixed', 'percent_bps' => 0, 'amount_minor' => 300000,
            'first_order_only' => true, 'max_uses_per_customer' => 1]);
        $this->code(['code' => 'LUNCH', 'kind' => 'percent', 'percent_bps' => 1250, 'max_uses_per_customer' => 3]);

        $offers = $this->listing()->json('data.restaurants.0.offers');

        $this->assertSame(['12.5% off', '3 000 FC off'], array_column($offers, 'label'));
        $this->assertSame(['percent_off', 'amount_off'], array_column($offers, 'kind'));
        $this->assertContains('Up to 3 times per customer.', $offers[0]['conditions']);
        $this->assertNotContains('For your first TastyLife order only.', $offers[0]['conditions']);
        $this->assertContains('For your first TastyLife order only.', $offers[1]['conditions']);
        $this->assertSame('12,5 % de réduction', $this->listing('fr')->json('data.restaurants.0.offers.0.label'));
    }

    #[Test]
    public function a_code_that_cannot_be_used_here_now_is_not_offered(): void
    {
        $elsewhere = City::factory()->create(['code' => 'lubumbashi', 'name' => 'Lubumbashi', 'timezone' => 'Africa/Lubumbashi']);

        $this->code(['code' => 'OFF', 'active' => false]);
        // Not chosen by staff to show to customers: handed out privately.
        $this->code(['code' => 'PRIVATE', 'advertised' => false]);
        $this->code(['code' => 'LATER', 'starts_at' => now()->addDay()]);
        $this->code(['code' => 'OVER', 'starts_at' => now()->subWeek(), 'ends_at' => now()->subMinute()]);
        $this->code(['code' => 'GONE', 'max_uses_total' => 5, 'uses_count' => 5]);
        $this->code(['code' => 'EVERYWHERE', 'restaurant_id' => null]);
        $this->code(['code' => 'OTHERS', 'restaurant_id' => Restaurant::factory()->create()->id]);
        $this->code(['code' => 'LUBUMBASHI', 'city_id' => $elsewhere->id]);

        $this->listing()->assertJsonPath('data.restaurants.0.offers', []);
        $this->menu()->assertJsonPath('data.restaurant.offers', []);

        // Tied to this branch's own city, it is offered.
        $this->code(['code' => 'HERE', 'city_id' => $this->branch->city_id]);
        $this->assertSame(['HERE'], array_map(
            fn (array $o): string => explode(' ', $o['conditions'][0])[3],
            $this->listing()->json('data.restaurants.0.offers'),
        ));
    }

    #[Test]
    public function an_amount_in_another_currency_is_converted_or_the_offer_is_left_out(): void
    {
        $this->code(['code' => 'DOLLAR', 'kind' => 'fixed', 'percent_bps' => 0, 'amount_minor' => 200, 'currency' => 'USD']);

        // No rate entered: no figure is made up.
        $this->listing()->assertJsonPath('data.restaurants.0.offers', []);

        app(ExchangeRates::class)->record(Currency::USD, Currency::CDF, '2850', CarbonImmutable::now()->subDay(), User::factory()->admin()->create());

        $this->listing()->assertJsonPath('data.restaurants.0.offers.0.label', '5 700 FC off');
    }

    #[Test]
    public function offers_are_live_while_the_list_and_the_menu_are_cached(): void
    {
        app(CatalogueCache::class)->bump();
        $this->listing()->assertJsonPath('data.restaurants.0.offers', []);
        $this->menu()->assertJsonPath('data.restaurant.offers', []);

        // Nothing here bumps the catalogue cache.
        $code = $this->code();
        $this->listing()->assertJsonPath('data.restaurants.0.offers.0.label', '20% off');
        $this->menu()->assertJsonPath('data.restaurant.offers.0.label', '20% off');

        $code->forceFill(['active' => false])->save();
        $this->listing()->assertJsonPath('data.restaurants.0.offers', []);
        $this->menu()->assertJsonPath('data.restaurant.offers', []);
    }
}
