<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Application\Cities\CityDirectory;
use App\Application\Customers\CartValidator;
use App\Application\Customers\CatalogueCache;
use App\Application\Customers\OrderPlacement;
use App\Application\Dispatch\DriverEligibility;
use App\Application\Money\ExchangeRates;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Domain\Shared\Money;
use App\Models\City;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneCell;
use App\Models\Driver;
use App\Models\ExchangeRate;
use App\Models\Order;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * Cities and money that knows its currency (audit G-117, G-40, NF-050, G-122).
 */
final class MoneyAndCitiesTest extends TestCase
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
    public function francs_and_dollars_are_never_added_together(): void
    {
        $this->assertSame(300, Money::of(100, 'CDF')->plus(Money::of(200, 'CDF'))->minor);

        try {
            Money::of(100, 'CDF')->plus(Money::of(100, 'USD'));
            $this->fail('Adding dollars to francs was accepted.');
        } catch (DomainException $e) {
            $this->assertSame(ErrorCode::CurrencyMismatch, $e->errorCode);
        }
    }

    #[Test]
    public function a_rate_converts_both_ways_and_the_rate_in_force_at_the_time_is_used(): void
    {
        $rates = app(ExchangeRates::class);
        $rates->record(Currency::USD, Currency::CDF, '2800', CarbonImmutable::parse('2026-11-01'), $this->admin);
        $rates->record(Currency::USD, Currency::CDF, '2850', CarbonImmutable::parse('2026-12-01'), $this->admin);

        // $1.00 today is 2,850 francs.
        $this->assertSame(285000, $rates->convert(Money::of(100, 'USD'), Currency::CDF)->minor);
        // In November it was 2,800.
        $this->assertSame(280000, $rates->convert(Money::of(100, 'USD'), Currency::CDF, CarbonImmutable::parse('2026-11-15'))->minor);
        // The other way, rounded half-up to whole cents.
        $this->assertSame(100, $rates->convert(Money::of(285000, 'CDF'), Currency::USD)->minor);
    }

    #[Test]
    public function a_missing_rate_refuses_rather_than_guesses(): void
    {
        $this->expectExceptionObject(DomainException::of(ErrorCode::ExchangeRateMissing));
        app(ExchangeRates::class)->convert(Money::of(100, 'USD'), Currency::CDF);
    }

    #[Test]
    public function rates_are_history_and_cannot_be_edited(): void
    {
        $rate = app(ExchangeRates::class)->record(Currency::USD, Currency::CDF, '2850', CarbonImmutable::now(), $this->admin);

        $this->expectException(QueryException::class);
        DB::table('exchange_rates')->where('id', $rate->id)->update(['rate' => '1']);
    }

    #[Test]
    public function administrators_enter_rates_and_see_the_history(): void
    {
        $this->actingAs($this->admin)->postJson('/api/v1/admin/exchange-rates', [
            'base_currency' => 'USD', 'quote_currency' => 'CDF', 'rate' => '2850.5', 'note' => 'Bank rate',
        ], ['Idempotency-Key' => 'rate-1'])->assertCreated();

        $this->actingAs($this->admin)->getJson('/api/v1/admin/exchange-rates')
            ->assertOk()
            ->assertJsonPath('data.history.0.rate', '2850.50000000')
            ->assertJsonPath('data.history.0.note', 'Bank rate');

        $this->assertSame(1, ExchangeRate::count());
    }

    #[Test]
    public function kinshasa_is_the_default_city_and_new_records_belong_to_it(): void
    {
        $kinshasa = City::where('is_default', true)->firstOrFail();

        $this->assertSame('kinshasa', $kinshasa->code);
        $this->assertSame('CDF', $kinshasa->currency);
        $this->assertSame('Africa/Kinshasa', $kinshasa->timezone);
        $this->assertSame($kinshasa->id, $this->restaurant->fresh()->city_id);
        $this->assertSame($kinshasa->id, $this->branch->fresh()->city_id);
        $this->assertSame('CDF', $this->branch->fresh()->currency);
        $this->assertSame($kinshasa->id, Driver::factory()->create()->city_id);
        $this->assertSame(24, $kinshasa->districts()->count());
    }

    #[Test]
    public function a_franc_order_is_priced_exactly_as_before(): void
    {
        $line = [['item_id' => $this->dish->public_id, 'quantity' => 2]];
        $quote = app(CartValidator::class)->validate($this->branch->fresh(['restaurant']), $line, ...self::HOME);

        $this->assertSame('CDF', $quote['currency']);
        $this->assertSame(1700000, $quote['subtotal_centimes']);
        $fee = $quote['delivery_fee_centimes'];
        $this->assertSame(1700000 + $fee, $quote['total_centimes']);

        $order = app(OrderPlacement::class)->place($this->customer, $this->branch, $this->address, $line, 'k-1',
            clientTotalCentimes: 1700000 + $fee);

        $this->assertSame('CDF', $order->currency);
        $this->assertSame(1700000 + $fee, $order->total_centimes);
    }

    #[Test]
    public function a_dollar_branch_gets_the_franc_fee_converted_at_the_rate(): void
    {
        $this->restaurant->forceFill(['currency' => 'USD'])->save();
        $this->branch->forceFill(['currency' => 'USD'])->save();
        $line = [['item_id' => $this->dish->public_id, 'quantity' => 1]];

        try {
            app(CartValidator::class)->validate($this->branch->fresh(['restaurant']), $line, ...self::HOME);
            $this->fail('Priced a dollar order with a franc fee and no rate.');
        } catch (DomainException $e) {
            $this->assertSame(ErrorCode::ExchangeRateMissing, $e->errorCode);
        }

        app(ExchangeRates::class)->record(Currency::USD, Currency::CDF, '2500', CarbonImmutable::now()->subDay(), $this->admin);
        $quote = app(CartValidator::class)->validate($this->branch->fresh(['restaurant']), $line, ...self::HOME);

        $this->assertSame('USD', $quote['currency']);
        $francFee = app(CartValidator::class)->validate(tap($this->branch->fresh(['restaurant']), function ($b): void {
            $b->restaurant->currency = 'CDF';
            $b->currency = 'CDF';
        }), $line, ...self::HOME)['delivery_fee_centimes'];
        $this->assertSame((int) round($francFee / 2500), $quote['delivery_fee_centimes']);
    }

    #[Test]
    public function a_branch_selling_in_another_currency_than_its_menu_is_refused(): void
    {
        $this->branch->forceFill(['currency' => 'USD'])->save();

        $this->expectExceptionObject(DomainException::of(ErrorCode::CurrencyMismatch));
        app(CartValidator::class)->validate($this->branch->fresh(['restaurant']), [['item_id' => $this->dish->public_id, 'quantity' => 1]], ...self::HOME);
    }

    #[Test]
    public function discovery_shows_only_the_city_the_point_is_in(): void
    {
        $lubumbashi = City::create(['code' => 'lubumbashi', 'name' => 'Lubumbashi', 'country_code' => 'CD',
            'timezone' => 'Africa/Lubumbashi', 'currency' => 'CDF']);

        $this->getJson('/api/v1/customer/restaurants?lat='.self::HOME[0].'&lng='.self::HOME[1])
            ->assertOk()->assertJsonCount(1, 'data.restaurants')
            ->assertJsonPath('data.city.code', 'kinshasa')
            ->assertJsonPath('data.city.support.phone', '+243897005500');

        // The branch moves to another city: a point in Kinshasa no longer sees it.
        $this->branch->forceFill(['city_id' => $lubumbashi->id])->save();
        app(CatalogueCache::class)->bump();

        $this->getJson('/api/v1/customer/restaurants?lat='.self::HOME[0].'&lng='.self::HOME[1])
            ->assertOk()->assertJsonCount(0, 'data.restaurants');
    }

    #[Test]
    public function a_point_inside_a_city_zone_belongs_to_that_city(): void
    {
        $lubumbashi = City::create(['code' => 'lubumbashi', 'name' => 'Lubumbashi', 'country_code' => 'CD',
            'timezone' => 'Africa/Lubumbashi', 'currency' => 'CDF']);
        $zone = DeliveryZone::create(['name' => 'Centre', 'active' => true, 'city_id' => $lubumbashi->id]);
        DeliveryZoneCell::create(['delivery_zone_id' => $zone->id, 'h3_cell' => '88abcdefabcdeff']);

        $this->assertSame($lubumbashi->id, app(CityDirectory::class)->forCell('88abcdefabcdeff')->id);
        $this->assertTrue(app(CityDirectory::class)->forCell('88aaaaaaaaaaaaa')->is_default);
    }

    #[Test]
    public function a_driver_is_only_offered_orders_in_their_own_city(): void
    {
        $other = City::create(['code' => 'goma', 'name' => 'Goma', 'country_code' => 'CD', 'timezone' => 'Africa/Lubumbashi', 'currency' => 'CDF']);
        $driver = Driver::factory()->approved()->online()->create(['city_id' => $other->id]);
        $order = Order::factory()->ready()->create(['branch_id' => $this->branch->id]);

        $this->assertSame(DriverEligibility::CITY, app(DriverEligibility::class)->reject($driver, $order, $this->branch));
    }

    #[Test]
    public function admins_manage_cities_and_districts(): void
    {
        $city = $this->actingAs($this->admin)->postJson('/api/v1/admin/cities', [
            'code' => 'lubumbashi', 'name' => 'Lubumbashi', 'country_code' => 'CD', 'timezone' => 'Africa/Lubumbashi',
            'currency' => 'USD', 'support_phone' => '+243810000000',
        ])->assertCreated()->json('data.id');

        $this->actingAs($this->admin)->postJson("/api/v1/admin/cities/{$city}/districts", ['name' => 'Kenya'])->assertCreated();

        // A restaurant pricing in francs cannot move to a dollar city.
        $this->actingAs($this->admin)->putJson("/api/v1/admin/restaurants/{$this->restaurant->public_id}/city", ['city_id' => $city])
            ->assertStatus(409)->assertJsonPath('error.code', 'CURRENCY_MISMATCH');

        // The default city cannot be switched off.
        $kinshasa = City::where('is_default', true)->value('public_id');
        $this->actingAs($this->admin)->patchJson("/api/v1/admin/cities/{$kinshasa}", ['active' => false])->assertStatus(422);

        $this->actingAs(User::factory()->owner()->create())->getJson('/api/v1/admin/cities')->assertForbidden();
    }

    #[Test]
    public function the_public_city_list_carries_support_contacts(): void
    {
        $this->getJson('/api/v1/customer/cities')->assertOk()
            ->assertJsonPath('data.0.code', 'kinshasa')
            ->assertJsonPath('data.0.support.email', 'support@tastylife.cd');
    }
}
