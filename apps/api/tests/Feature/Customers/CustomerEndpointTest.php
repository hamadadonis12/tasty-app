<?php

declare(strict_types=1);

namespace Tests\Feature\Customers;

use App\Application\Customers\CustomerAuthService;
use App\Domain\Providers\H3Index;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\BranchMenuItem;
use App\Models\Customer;
use App\Models\DeliveryZone;
use App\Models\DeliveryZoneCell;
use App\Models\Driver;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Restaurant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

final class CustomerEndpointTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = [-4.3167, 15.3000];

    private const FAR_AWAY = [-4.3667, 15.3667];

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['otp.expose_in_responses' => true]);
        Carbon::setTestNow(Carbon::parse('2026-09-29 09:00:00', 'UTC'));

        $zone = DeliveryZone::create(['name' => 'Gombe', 'active' => true]);
        DeliveryZoneCell::create([
            'delivery_zone_id' => $zone->id,
            'h3_cell' => app(H3Index::class)
                ->latLngToCell(self::HOME[0], self::HOME[1], (int) config('dispatch.h3.resolution')),
        ]);

        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->branch = Branch::factory()->create([
            'restaurant_id' => $restaurant->id,
            'name' => 'Gombe',
            'delivery_zone_id' => $zone->id,
        ]);

        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')
                ->create(['branch_id' => $this->branch->id]);
        }

        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        MenuItem::factory()->create(['menu_category_id' => $category->id, 'name' => 'Lab Classic']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array{customer: Customer, token: string} */
    private function registerCustomer(string $phone = '+243850000001', string $email = 'a@example.test'): array
    {
        $auth = app(CustomerAuthService::class);

        $begin = $auth->beginSignup([
            'first_name' => 'Jérôme',
            'last_name' => 'Kalala',
            'email' => $email,
            'phone' => $phone,
            'address' => [
                'label' => 'Home',
                'address' => 'Avenue Kasa-Vubu 45, Kintambo',
                'lat' => self::HOME[0],
                'lng' => self::HOME[1],
            ],
        ]);

        return $auth->verifySignup($phone, $begin['code'], 'customer-app', $begin['registration_id']);
    }

    // --- Guest browsing --------------------------------------------------------

    #[Test]
    public function search_finds_dishes_in_menus_the_phone_never_opened(): void
    {
        // Audit CA-32.
        $point = 'lat='.self::HOME[0].'&lng='.self::HOME[1];

        $this->getJson("/api/v1/customer/search?q=classic&{$point}")
            ->assertOk()
            ->assertJsonPath('data.dishes.0.name', 'Lab Classic')
            ->assertJsonPath('data.dishes.0.restaurant', 'Burger Lab')
            ->assertJsonPath('data.dishes.0.branch_id', $this->branch->public_id);

        $this->getJson("/api/v1/customer/search?q=burger&{$point}")
            ->assertOk()
            ->assertJsonPath('data.restaurants.0.name', 'Burger Lab');

        // A dish the branch has hidden is not offered.
        BranchMenuItem::create([
            'branch_id' => $this->branch->id,
            'menu_item_id' => MenuItem::where('name', 'Lab Classic')->value('id'),
            'availability' => 'hidden',
        ]);
        $this->getJson("/api/v1/customer/search?q=classic&{$point}")->assertOk()->assertJsonCount(0, 'data.dishes');

        // Far away, nothing reaches the customer.
        $this->getJson('/api/v1/customer/search?q=classic&lat=-11.66&lng=27.48')->assertOk()->assertJsonCount(0, 'data.dishes');
    }

    #[Test]
    public function search_by_dish_id_says_which_branch_in_reach_sells_it(): void
    {
        // A marketing message that links to a dish (close-out, marketing inbox).
        $point = 'lat='.self::HOME[0].'&lng='.self::HOME[1];
        $dish = MenuItem::where('name', 'Lab Classic')->firstOrFail();

        $this->getJson("/api/v1/customer/search?item={$dish->public_id}&{$point}")
            ->assertOk()
            ->assertJsonCount(1, 'data.dishes')
            ->assertJsonCount(0, 'data.restaurants')
            ->assertJsonPath('data.dishes.0.id', $dish->public_id)
            ->assertJsonPath('data.dishes.0.branch_id', $this->branch->public_id);

        // Another dish id finds nothing; neither does a place out of reach.
        $this->getJson('/api/v1/customer/search?item=00000000-0000-4000-8000-000000000000&'.$point)->assertOk()->assertJsonCount(0, 'data.dishes');
        $this->getJson("/api/v1/customer/search?item={$dish->public_id}&lat=-11.66&lng=27.48")->assertOk()->assertJsonCount(0, 'data.dishes');

        // Neither a word nor a dish: refused.
        $this->getJson("/api/v1/customer/search?{$point}")->assertUnprocessable();
        $this->getJson("/api/v1/customer/search?item=not-an-id&{$point}")->assertUnprocessable();
    }

    #[Test]
    public function a_guest_can_check_coverage_without_an_account(): void
    {
        $this->getJson('/api/v1/customer/serviceability?lat='.self::HOME[0].'&lng='.self::HOME[1])
            ->assertOk()
            ->assertJsonPath('data.serviceable', true)
            ->assertJsonPath('data.branch_count', 1);
    }

    #[Test]
    public function a_guest_sees_only_restaurants_that_reach_the_chosen_point(): void
    {
        $here = $this->getJson('/api/v1/customer/restaurants?lat='.self::HOME[0].'&lng='.self::HOME[1])
            ->assertOk();

        $this->assertCount(1, $here->json('data.restaurants'));
        $this->assertSame('Burger Lab', $here->json('data.restaurants.0.name'));

        // The brief's example: the customer moves outside the zone.
        $elsewhere = $this->getJson('/api/v1/customer/restaurants?lat='.self::FAR_AWAY[0].'&lng='.self::FAR_AWAY[1])
            ->assertOk();

        $this->assertCount(0, $elsewhere->json('data.restaurants'));
    }

    #[Test]
    public function coordinates_are_required_and_validated(): void
    {
        $this->getJson('/api/v1/customer/restaurants')
            ->assertStatus(422)->assertJsonPath('error.code', 'VALIDATION_FAILED');

        $this->getJson('/api/v1/customer/restaurants?lat=900&lng=15')
            ->assertStatus(422);
    }

    #[Test]
    public function a_guest_can_open_a_menu_for_a_branch_that_reaches_them(): void
    {
        $response = $this->getJson(
            "/api/v1/customer/branches/{$this->branch->public_id}/menu?lat=".self::HOME[0].'&lng='.self::HOME[1]
        )->assertOk();

        $this->assertSame('Burger Lab', $response->json('data.restaurant.name'));
        $this->assertNotEmpty($response->json('data.categories.0.items'));
    }

    #[Test]
    public function the_menu_is_refused_from_an_address_the_branch_cannot_reach(): void
    {
        // A customer can hold a link, change location and come back; the menu
        // must not quietly become orderable from an address out of coverage.
        $this->getJson(
            "/api/v1/customer/branches/{$this->branch->public_id}/menu?lat=".self::FAR_AWAY[0].'&lng='.self::FAR_AWAY[1]
        )->assertStatus(403)->assertJsonPath('error.details.hint', 'out_of_coverage');
    }

    // --- Authentication over HTTP ----------------------------------------------

    #[Test]
    public function a_customer_registers_and_receives_a_token(): void
    {
        $begin = $this->postJson('/api/v1/customer/auth/signup', [
            'first_name' => 'Jérôme',
            'last_name' => 'Kalala',
            'email' => 'jerome@example.test',
            'phone' => '0850000001',
            'address' => [
                'label' => 'Home',
                'address' => 'Avenue Kasa-Vubu 45, Kintambo',
                'floor' => '3',
                'lat' => self::HOME[0],
                'lng' => self::HOME[1],
            ],
        ])->assertStatus(201);

        // The number was typed locally and normalised before anything used it.
        $this->assertSame('••••0001', $begin->json('data.phone'));
        $this->assertFalse($begin->json('data.sent'), 'No provider is configured, and it should say so.');

        $verify = $this->postJson('/api/v1/customer/auth/signup/verify', [
            'phone' => '+243850000001',
            'code' => $begin->json('data.code'),
            'device_name' => 'customer-app',
            'registration_id' => $begin->json('data.registration_id'),
        ])->assertStatus(201);

        $this->assertNotEmpty($verify->json('data.token'));
        $this->assertTrue($verify->json('data.customer.phone_verified'));
        $this->assertSame('3', $verify->json('data.address.floor'));
        $this->assertTrue($verify->json('data.address.is_default'));
    }

    #[Test]
    public function where_a_new_customer_heard_of_tastylife_is_kept_when_they_answer(): void
    {
        $begin = $this->postJson('/api/v1/customer/auth/signup', [
            'first_name' => 'Grace', 'last_name' => 'Kalala',
            'email' => 'grace@example.test', 'phone' => '0850000009',
            'heard_from' => 'tiktok',
        ])->assertStatus(201);

        $this->postJson('/api/v1/customer/auth/signup/verify', [
            'phone' => '+243850000009',
            'code' => $begin->json('data.code'),
            'device_name' => 'customer-app',
            'registration_id' => $begin->json('data.registration_id'),
        ])->assertStatus(201);

        $this->assertSame('tiktok', Customer::query()->where('email', 'grace@example.test')->value('heard_from'));

        // Only the listed answers.
        $this->postJson('/api/v1/customer/auth/signup', [
            'first_name' => 'A', 'last_name' => 'B', 'email' => 'ab@example.test', 'phone' => '0850000008',
            'heard_from' => 'billboard-in-space',
        ])->assertStatus(422)->assertJsonStructure(['error' => ['details' => ['heard_from']]]);
    }

    #[Test]
    public function signup_validates_its_inputs(): void
    {
        $this->postJson('/api/v1/customer/auth/signup', [
            'first_name' => '',
            'email' => 'not-an-email',
            'phone' => '0850000001',
        ])->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['first_name', 'last_name', 'email']]]);
    }

    #[Test]
    public function an_address_sent_at_signup_requires_coordinates(): void
    {
        $this->postJson('/api/v1/customer/auth/signup', [
            'first_name' => 'A', 'last_name' => 'B',
            'email' => 'ab@example.test', 'phone' => '0850000002',
            'address' => ['address' => 'Somewhere in Kinshasa'],
        ])->assertStatus(422)
            ->assertJsonStructure(['error' => ['details' => ['address.lat', 'address.lng']]]);
    }

    #[Test]
    public function the_profile_endpoint_restores_a_session(): void
    {
        $registered = $this->registerCustomer();

        $response = $this->withToken($registered['token'])
            ->getJson('/api/v1/customer/me')->assertOk();

        $this->assertSame('Jérôme', $response->json('data.customer.first_name'));
        $this->assertCount(1, $response->json('data.addresses'));
        // Zero, from the ledger - not a seeded balance.
        $this->assertSame(0, $response->json('data.customer.loyalty_balance'));
    }

    #[Test]
    public function an_unauthenticated_caller_gets_nothing_private(): void
    {
        foreach ([
            ['get', '/api/v1/customer/me'],
            ['get', '/api/v1/customer/addresses'],
        ] as [$method, $path]) {
            $this->{$method.'Json'}($path)->assertStatus(401);
        }
    }

    // --- Addresses ---------------------------------------------------------------

    #[Test]
    public function a_customer_manages_their_own_addresses(): void
    {
        $registered = $this->registerCustomer();
        $token = $registered['token'];

        $created = $this->withToken($token)->postJson('/api/v1/customer/addresses', [
            'label' => 'Work',
            'address' => 'Boulevard du 30 Juin 12, Gombe',
            'commune' => 'Gombe',
            'building' => 'Immeuble Sonas',
            'floor' => '5',
            'lat' => self::HOME[0],
            'lng' => self::HOME[1],
        ])->assertStatus(201);

        $this->assertSame('Work', $created->json('data.label'));
        // Derived server-side: it decides which restaurants are reachable.
        $this->assertMatchesRegularExpression('/^[0-9a-f]{15}$/', $created->json('data.h3_cell'));

        $this->withToken($token)->getJson('/api/v1/customer/addresses')
            ->assertOk()->assertJsonCount(2, 'data');

        $id = $created->json('data.id');

        $this->withToken($token)->patchJson("/api/v1/customer/addresses/{$id}", [
            'floor' => '6',
        ])->assertOk()->assertJsonPath('data.floor', '6');

        $this->withToken($token)->postJson("/api/v1/customer/addresses/{$id}/default")
            ->assertOk()->assertJsonPath('data.is_default', true);

        $this->withToken($token)->deleteJson("/api/v1/customer/addresses/{$id}")->assertNoContent();

        $this->withToken($token)->getJson('/api/v1/customer/addresses')
            ->assertOk()->assertJsonCount(1, 'data');
    }

    #[Test]
    public function deleting_the_default_promotes_another_rather_than_leaving_none(): void
    {
        $registered = $this->registerCustomer();
        $token = $registered['token'];

        $second = $this->withToken($token)->postJson('/api/v1/customer/addresses', [
            'label' => 'Work', 'address' => 'Elsewhere',
            'lat' => self::HOME[0], 'lng' => self::HOME[1],
        ])->json('data.id');

        $first = $registered['address']->public_id;

        $this->withToken($token)->deleteJson("/api/v1/customer/addresses/{$first}")->assertNoContent();

        // Otherwise the account points at an address that no longer exists.
        $remaining = $this->withToken($token)->getJson('/api/v1/customer/addresses')->json('data');
        $this->assertCount(1, $remaining);
        $this->assertSame($second, $remaining[0]['id']);
        $this->assertTrue($remaining[0]['is_default']);
    }

    // --- Isolation ---------------------------------------------------------------

    #[Test]
    public function one_customer_cannot_touch_another_customers_address(): void
    {
        $mine = $this->registerCustomer('+243850000001', 'one@example.test');

        Carbon::setTestNow(now()->addMinutes(5));
        $theirs = $this->registerCustomer('+243850000002', 'two@example.test');

        $theirAddress = $theirs['address']->public_id;

        // Not-found rather than forbidden, so address ids cannot be probed.
        foreach ([
            ['patchJson', "/api/v1/customer/addresses/{$theirAddress}", ['floor' => '9']],
            ['postJson', "/api/v1/customer/addresses/{$theirAddress}/default", []],
            ['deleteJson', "/api/v1/customer/addresses/{$theirAddress}", []],
        ] as [$method, $path, $body]) {
            $this->withToken($mine['token'])->{$method}($path, $body)->assertStatus(404);
        }

        $this->assertSame('Home', $theirs['address']->fresh()->label);
    }

    #[Test]
    public function one_customers_profile_never_contains_anothers_data(): void
    {
        $mine = $this->registerCustomer('+243850000001', 'one@example.test');

        Carbon::setTestNow(now()->addMinutes(5));
        $this->registerCustomer('+243850000002', 'two@example.test');

        $response = $this->withToken($mine['token'])->getJson('/api/v1/customer/me')->assertOk();

        $this->assertStringNotContainsString('two@example.test', $response->getContent());
        $this->assertStringNotContainsString('+243850000002', $response->getContent());
    }

    #[Test]
    public function a_driver_token_cannot_reach_the_customer_surface(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();

        $this->actingAs($driver->user)->getJson('/api/v1/customer/me')->assertStatus(403);
        $this->actingAs($driver->user)->getJson('/api/v1/customer/addresses')->assertStatus(403);
    }

    #[Test]
    public function logging_out_revokes_only_this_device(): void
    {
        $registered = $this->registerCustomer();
        $token = $registered['token'];

        $this->withToken($token)->getJson('/api/v1/customer/me')->assertOk();
        $this->withToken($token)->postJson('/api/v1/customer/logout')->assertNoContent();
        $this->forgetAuthenticatedUser();

        $this->withToken($token)->getJson('/api/v1/customer/me')->assertStatus(401);
    }

    #[Test]
    public function no_response_ever_carries_a_password_or_a_code_hash(): void
    {
        $registered = $this->registerCustomer();

        $bodies = [
            $this->withToken($registered['token'])->getJson('/api/v1/customer/me')->getContent(),
            $this->withToken($registered['token'])->getJson('/api/v1/customer/addresses')->getContent(),
            $this->getJson('/api/v1/customer/restaurants?lat='.self::HOME[0].'&lng='.self::HOME[1])->getContent(),
        ];

        foreach ($bodies as $body) {
            foreach (['password', 'code_hash', '$2y$', '$argon2'] as $secret) {
                $this->assertStringNotContainsString($secret, $body);
            }
        }
    }
}
