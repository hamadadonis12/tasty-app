<?php

declare(strict_types=1);

namespace Tests\Feature\EndToEnd;

use App\Application\Dispatch\DispatchService;
use App\Application\Restaurants\RestaurantKyc;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Menus\Availability;
use App\Models\Branch;
use App\Models\BranchMenuItem;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The documented demo, executed over HTTP.
 *
 * Every step goes through the real API with the real seeded accounts. It is
 * written as one test on purpose: the walkthrough is a sequence, and a broken
 * step four is only meaningful in the context of steps one to three having
 * worked. A suite of independent tests would each pass while the journey they
 * describe did not.
 *
 * This is what "the demo works" is allowed to mean. If it fails, the demo is
 * broken regardless of what any other test says.
 */
final class DemoWalkthroughTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'tastylife-demo-only';

    private array $tokens = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['demo.password' => self::PASSWORD, 'demo.endpoints_enabled' => true]);
        $this->seed(DemoSeeder::class);
    }

    /**
     * Sign in the way each client does, and keep the token.
     */
    private function signIn(string $identifier, bool $asDevice = false): string
    {
        $response = $this->postJson('/api/v1/auth/login', array_filter([
            'identifier' => $identifier,
            'password' => self::PASSWORD,
            'device_name' => $asDevice ? 'demo-device' : null,
        ]))->assertOk();

        return $this->tokens[$identifier] = $asDevice
            ? $response->json('data.token')
            : '';
    }

    private function as(string $identifier): self
    {
        $user = User::where('email', $identifier)->orWhere(fn ($q) => $q->wherePhone($identifier))->sole();
        $this->forgetAuthenticatedUser();
        $this->actingAs($user);

        return $this;
    }

    #[Test]
    public function the_documented_demo_runs_from_seed_to_paid_delivery(): void
    {
        // ---- 2. The seed produced the documented scenarios -----------------
        $this->assertDatabaseHas('orders', ['reference' => 'TL-DEMO01', 'status' => 'ready']);
        $this->assertDatabaseHas('orders', ['reference' => 'TL-DEMO02', 'status' => 'picked_up']);
        $this->assertDatabaseHas('orders', ['reference' => 'TL-DEMO03', 'status' => 'delivered']);

        $burgerLab = Restaurant::where('slug', 'burger-lab')->sole();
        $gombe = Branch::where('restaurant_id', $burgerLab->id)->where('name', 'Gombe')->sole();
        $limete = Branch::where('restaurant_id', $burgerLab->id)->where('name', 'Limete')->sole();

        // ---- 3-4. The owner signs in and sees both branches ----------------
        $this->signIn('owner@burgerlab.test', asDevice: true);

        $restaurants = $this->as('owner@burgerlab.test')
            ->getJson('/api/v1/owner/restaurants')->assertOk()->json('data');

        $this->assertCount(1, $restaurants);
        $this->assertSame('Burger Lab', $restaurants[0]['name']);
        $this->assertCount(2, $restaurants[0]['branches']);

        // Switching between them is just a different scope on the same calls.
        foreach ([$gombe, $limete] as $branch) {
            $this->as('owner@burgerlab.test')
                ->getJson("/api/v1/owner/branches/{$branch->public_id}/dashboard")
                ->assertOk()->assertJsonPath('data.read_only', false);
        }

        // ---- 5. Edit an item price and save it -----------------------------
        $menu = $this->as('owner@burgerlab.test')
            ->getJson("/api/v1/owner/branches/{$gombe->public_id}/menu")->assertOk()->json('data');

        $classic = collect($menu['categories'])->firstWhere('name', 'Burgers')['items'];
        $classic = collect($classic)->firstWhere('name', 'Cheese Burger EK');

        $this->as('owner@burgerlab.test')->patchJson(
            "/api/v1/owner/branches/{$gombe->public_id}/menu/items/{$classic['id']}",
            ['price_centimes' => 995000],
        )->assertOk()->assertJsonPath('data.price_centimes', 995000);

        // ---- 6. Mark another item out of stock until the next opening ------
        $fries = collect(collect($menu['categories'])->firstWhere('name', 'Wings')['items'])
            ->firstWhere('name', 'Bone-in Wings');

        $held = $this->as('owner@burgerlab.test')->patchJson(
            "/api/v1/owner/branches/{$gombe->public_id}/menu/items/{$fries['id']}/availability",
            ['availability' => Availability::OutOfStockUntilOpen->value],
        )->assertOk();

        $this->assertFalse($held->json('data.is_orderable'));
        $this->assertNotNull($held->json('data.out_of_stock_until'));

        // ---- 7. The ready order is visible ---------------------------------
        $orders = $this->as('owner@burgerlab.test')
            ->getJson("/api/v1/owner/branches/{$gombe->public_id}/orders?status=ready")
            ->assertOk()->json('data');

        $this->assertContains('TL-DEMO01', collect($orders)->pluck('reference'));
        $this->assertNull(collect($orders)->firstWhere('reference', 'TL-DEMO01')['driver']);

        // ---- 8-9. The administrator signs in and reviews Burger Lab --------
        $this->signIn('admin@tastylife.test', asDevice: true);

        $adminView = $this->as('admin@tastylife.test')
            ->getJson("/api/v1/admin/restaurants/{$burgerLab->public_id}")->assertOk();

        $this->assertCount(2, $adminView->json('data.branches'));
        $this->assertTrue($adminView->json('data.is_orderable'));

        // ---- 10. The manual Explore promotion is live ----------------------
        $promotions = $this->as('admin@tastylife.test')
            ->getJson('/api/v1/admin/promotions?state=active')->assertOk()->json('data');

        $this->assertNotEmpty($promotions);
        $this->assertSame('Burger Lab', $promotions[0]['restaurant']);
        $this->assertSame('manual', $promotions[0]['type']);

        $preview = $this->as('admin@tastylife.test')
            ->getJson('/api/v1/admin/promotions/preview')->assertOk()->json('data.results');

        $this->assertTrue($preview[0]['promoted']);
        $this->assertSame('Burger Lab', $preview[0]['restaurant']);

        // ---- 11. Eligible drivers are visible ------------------------------
        $roster = $this->as('admin@tastylife.test')
            ->getJson('/api/v1/admin/drivers?availability=online')->assertOk()->json('data');

        $this->assertNotEmpty($roster);

        foreach ($roster as $row) {
            $this->assertTrue($row['location']['is_fresh'], 'A seeded online driver has a stale fix.');
        }

        // ---- 12-14. The driver signs in and goes online --------------------
        $driverPhone = '+243900000001';
        $token = $this->signIn($driverPhone, asDevice: true);
        $this->assertNotEmpty($token);

        $profile = $this->as($driverPhone)->getJson('/api/v1/driver/profile')->assertOk();
        $this->assertSame('approved', $profile->json('data.kyc.status'));
        $this->assertFalse($profile->json('data.has_active_delivery'));

        $this->as($driverPhone)->postJson('/api/v1/driver/availability', ['online' => true])
            ->assertOk()->assertJsonPath('data.is_online', true);

        // A fresh fix, as the app would send on going online.
        $this->as($driverPhone)->postJson('/api/v1/driver/location', [
            'lat' => -4.3167, 'lng' => 15.3000, 'accuracy_m' => 6,
        ])->assertOk();

        // ---- 15. The backend dispatches the ready order --------------------
        $readyOrder = Order::where('reference', 'TL-DEMO01')->sole();
        app(DispatchService::class)->dispatch($readyOrder);

        $offers = $this->as($driverPhone)->getJson('/api/v1/driver/offers')->assertOk()->json('data');

        $this->assertCount(1, $offers, 'The nearest online driver should have been offered the ready order.');
        $offer = $offers[0];

        // The deadline is the server's, and the customer is still hidden.
        $this->assertNotNull($offer['expires_at']);
        $this->assertSame('Gombe', $offer['pickup']['branch']);
        $this->assertStringNotContainsString('Kintambo', json_encode($offer));

        // ---- 17. No other driver can take it -------------------------------
        $otherPhone = '+243900000003';
        $this->signIn($otherPhone, asDevice: true);
        $this->as($otherPhone)->postJson('/api/v1/driver/availability', ['online' => true])->assertOk();

        $this->as($otherPhone)->getJson('/api/v1/driver/offers')->assertOk()->assertJsonCount(0, 'data');
        $this->as($otherPhone)->postJson("/api/v1/driver/offers/{$offer['id']}/accept")
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'NOT_FOUND');

        // ---- 16. The intended driver accepts -------------------------------
        $accepted = $this->as($driverPhone)
            ->postJson("/api/v1/driver/offers/{$offer['id']}/accept", [], ['Idempotency-Key' => 'demo-accept'])
            ->assertOk();

        $deliveryId = $accepted->json('data.id');
        $this->assertSame('assigned', $accepted->json('data.stage'));

        // A retry of the same request returns the same delivery, not a second.
        $this->as($driverPhone)
            ->postJson("/api/v1/driver/offers/{$offer['id']}/accept", [], ['Idempotency-Key' => 'demo-accept'])
            ->assertOk()->assertJsonPath('data.id', $deliveryId);

        // ---- 18. Advance through the restaurant ----------------------------
        foreach (['toRestaurant', 'atRestaurant', 'pickedUp'] as $stage) {
            $this->as($driverPhone)
                ->postJson("/api/v1/driver/delivery/{$deliveryId}/advance", ['to_stage' => $stage])
                ->assertOk()->assertJsonPath('data.stage', $stage);
        }

        // ---- 19. Both portals see the assigned driver ----------------------
        $ownerOrder = $this->as('owner@burgerlab.test')
            ->getJson("/api/v1/owner/orders/{$readyOrder->public_id}")->assertOk();

        $panel = $ownerOrder->json('data.driver');
        $this->assertSame('Patrick M.', $panel['display_name']);
        $this->assertSame('moto', $panel['vehicle_type']);
        $this->assertSame('pickedUp', $panel['stage']);

        // And still nothing the restaurant is not entitled to.
        $this->assertStringNotContainsString($driverPhone, $ownerOrder->getContent());
        $this->assertFalse($panel['contact']['available']);

        $adminDelivery = $this->as('admin@tastylife.test')
            ->getJson("/api/v1/admin/deliveries/{$deliveryId}")->assertOk();

        $this->assertSame('pickedUp', $adminDelivery->json('data.stage'));
        $this->assertNotEmpty($adminDelivery->json('data.offers'));

        // ---- 20. On to the customer ----------------------------------------
        foreach (['toCustomer', 'arrived'] as $stage) {
            $this->as($driverPhone)
                ->postJson("/api/v1/driver/delivery/{$deliveryId}/advance", ['to_stage' => $stage])
                ->assertOk();
        }

        // ---- 21. The tester retrieves the code as the administrator --------
        $code = $this->as('admin@tastylife.test')
            ->getJson("/api/v1/admin/demo/handover-code/{$deliveryId}")
            ->assertOk()->json('data.code');

        $this->assertMatchesRegularExpression('/^\d{4}$/', $code);

        // The driver's own API never offers it.
        $driverView = $this->as($driverPhone)->getJson('/api/v1/driver/delivery/current')->getContent();
        $this->assertStringNotContainsString($code, $driverView);

        // A wrong code is refused and counted.
        $wrong = $code === '1234' ? '5678' : '1234';
        $this->as($driverPhone)
            ->postJson("/api/v1/driver/delivery/{$deliveryId}/handover", ['code' => $wrong])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'HANDOVER_CODE_INVALID')
            ->assertJsonPath('error.details.attempts_remaining', 4);

        // ---- 22-23. The correct code completes it, and pays once -----------
        $completed = $this->as($driverPhone)
            ->postJson("/api/v1/driver/delivery/{$deliveryId}/handover", ['code' => $code])
            ->assertOk();

        $this->assertSame('delivered', $completed->json('data.delivery.stage'));
        $this->assertNotNull($completed->json('data.earning.amount_centimes'));

        $delivery = Delivery::where('public_id', $deliveryId)->sole();

        // Five retries of a completion whose response was lost.
        for ($i = 0; $i < 5; $i++) {
            $this->as($driverPhone)
                ->postJson("/api/v1/driver/delivery/{$deliveryId}/handover", ['code' => $code])
                ->assertOk();
        }

        $this->assertSame(
            1,
            DriverEarning::where('delivery_id', $delivery->id)->count(),
            'A repeated completion paid the driver more than once.'
        );

        // ---- 24. The restaurant sees Delivered -----------------------------
        $this->as('owner@burgerlab.test')
            ->getJson("/api/v1/owner/orders/{$readyOrder->public_id}")
            ->assertOk()->assertJsonPath('data.status', 'delivered');

        // ---- 25. The administrator sees the completed delivery and trail ---
        $finished = $this->as('admin@tastylife.test')
            ->getJson("/api/v1/admin/deliveries/{$deliveryId}")->assertOk();

        $this->assertSame('delivered', $finished->json('data.stage'));

        $stages = collect($finished->json('data.events'))->pluck('to');
        foreach (['assigned', 'toRestaurant', 'atRestaurant', 'pickedUp', 'toCustomer', 'arrived', 'handover', 'delivered'] as $expected) {
            $this->assertContains($expected, $stages, "The history is missing {$expected}");
        }

        // The failed attempt is on record, and the code is not.
        $attempts = collect($finished->json('data.handover.attempts'))->pluck('result');
        $this->assertContains('invalid', $attempts);
        $this->assertContains('success', $attempts);
        $this->assertStringNotContainsString($code, $finished->getContent());

        $audit = $this->as('admin@tastylife.test')
            ->getJson('/api/v1/admin/audit-logs?action=demo.')->assertOk()->json('data');

        $this->assertSame('demo.handover_code.reissued', $audit[0]['action']);

        // ---- 26. A retryable failure leaves nothing corrupted --------------
        $this->as($driverPhone)
            ->postJson("/api/v1/driver/delivery/{$deliveryId}/advance", ['to_stage' => 'toRestaurant'])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'INVALID_STAGE_TRANSITION');

        $this->assertSame(DeliveryStage::Delivered, $delivery->fresh()->stage);
        $this->assertSame(1, DriverEarning::where('delivery_id', $delivery->id)->count());

        // ---- Earnings and history --------------------------------------------
        $earnings = $this->as($driverPhone)->getJson('/api/v1/driver/earnings?period=today')->assertOk();
        $this->assertGreaterThan(0, $earnings->json('data.total_centimes'));

        $history = $this->as($driverPhone)->getJson('/api/v1/driver/deliveries')->assertOk()->json('data');
        $this->assertContains('TL-DEMO01', collect($history)->pluck('reference'));
    }

    #[Test]
    public function the_seed_is_repeatable(): void
    {
        $before = [
            'users' => User::count(),
            'drivers' => Driver::count(),
            'orders' => Order::count(),
            'deliveries' => Delivery::count(),
            'earnings' => DriverEarning::count(),
        ];

        // Re-running must refresh the demo, not build a second copy of it.
        $this->seed(DemoSeeder::class);

        $this->assertSame($before['users'], User::count());
        $this->assertSame($before['drivers'], Driver::count());
        $this->assertSame($before['orders'], Order::count());
        $this->assertSame($before['deliveries'], Delivery::count());
        $this->assertSame($before['earnings'], DriverEarning::count());
    }

    #[Test]
    public function a_redeploy_keeps_what_the_owner_changed_in_the_portal(): void
    {
        // Jan 2027: each staging deploy re-runs this seed, and owners saw
        // their hours, prices and words go back to the demo ones.
        $branch = Branch::query()->where('name', 'like', '%Gombe%')->firstOrFail();
        $branch->hours()->delete();
        $branch->hours()->create(['weekday' => 5, 'opens_at' => '08:00:00', 'closes_at' => '05:30:00']);
        $branch->forceFill(['preparation_minutes' => 35])->save();
        $dish = \App\Models\MenuItem::query()->where('name', 'Cheese Burger EK')->firstOrFail();
        $dish->forceFill(['price_centimes' => 4_000_000, 'description' => 'Owner words'])->save();
        $restaurant = Restaurant::query()->where('slug', 'burger-lab')->firstOrFail();
        $restaurant->forceFill(['description' => 'Our story, by the owner'])->save();

        $this->seed(DemoSeeder::class);

        $this->assertSame(1, $branch->hours()->count());
        $this->assertSame('05:30', substr((string) $branch->hours()->value('closes_at'), 0, 5));
        $this->assertSame(35, (int) $branch->fresh()->preparation_minutes);
        $this->assertSame(4_000_000, (int) $dish->fresh()->price_centimes);
        $this->assertSame('Owner words', $dish->fresh()->description);
        $this->assertSame('Our story, by the owner', $restaurant->fresh()->description);
    }

    #[Test]
    public function the_demo_orders_add_up(): void
    {
        // QA item 5: TL-DEMO02 listed 62 100 FC of dishes under an 11 500 FC
        // subtotal. Every scripted order's subtotal is its lines, its total
        // the subtotal and the delivery fee.
        foreach (['TL-DEMO01', 'TL-DEMO02', 'TL-DEMO03'] as $reference) {
            $order = Order::where('reference', $reference)->firstOrFail();
            $lines = (int) $order->items()->sum('line_total_centimes');

            $this->assertGreaterThan(0, $lines, $reference);
            $this->assertSame($lines, (int) $order->subtotal_centimes, $reference);
            $this->assertSame($lines + (int) $order->delivery_fee_centimes, (int) $order->total_centimes, $reference);
        }

        // An older demo database with the wrong totals is put right by the next run.
        Order::where('reference', 'TL-DEMO02')->update(['subtotal_centimes' => 1150000, 'total_centimes' => 1400000]);
        $this->seed(DemoSeeder::class);
        $order = Order::where('reference', 'TL-DEMO02')->firstOrFail();
        $this->assertSame((int) $order->items()->sum('line_total_centimes'), (int) $order->subtotal_centimes);
    }

    #[Test]
    public function the_seed_produces_the_documented_driver_scenarios(): void
    {
        $drivers = Driver::with(['user', 'currentLocation'])->get();

        $this->assertGreaterThanOrEqual(3, $drivers->count());

        $approvedOnline = $drivers->first(fn (Driver $d): bool => $d->kyc_status->value === 'approved' && $d->isOnline());
        $offline = $drivers->first(fn (Driver $d): bool => ! $d->isOnline() && $d->kyc_status->value === 'approved');
        $pending = $drivers->first(fn (Driver $d): bool => $d->kyc_status->value === 'pending');

        $this->assertNotNull($approvedOnline, 'No approved, online driver was seeded.');
        $this->assertNotNull($offline, 'No approved but offline driver was seeded.');
        $this->assertNotNull($pending, 'No driver awaiting KYC was seeded.');

        // Different H3 cells, so ring expansion and ranking have something
        // real to separate rather than a pile of identical candidates.
        $cells = $drivers->map(fn (Driver $d): ?string => $d->currentLocation?->h3_cell)->filter();
        $this->assertSame($cells->count(), $cells->unique()->count(), 'Seeded drivers share an H3 cell.');
    }

    #[Test]
    public function the_seed_produces_two_owners_who_cannot_see_each_other(): void
    {
        /*
         * With one owner in the database, "you see your own restaurant" and
         * "you see every restaurant" are the same output, so a scoping bug
         * would be invisible to anyone walking through the demo by hand. The
         * seed therefore carries a second owner on a different restaurant.
         */
        $burgerLab = $this->as('owner@burgerlab.test')
            ->getJson('/api/v1/owner/restaurants')->assertOk()->json('data');

        $shawarmama = $this->as('owner@shawarmama.test')
            ->getJson('/api/v1/owner/restaurants')->assertOk()->json('data');

        $this->assertSame(['Burger Lab'], array_column($burgerLab, 'name'));
        $this->assertSame(["Shawar'Mama"], array_column($shawarmama, 'name'));

        // And the other owner's branch is not reachable by asking for it
        // directly. Not found rather than forbidden: a 403 would confirm the
        // branch exists to somebody guessing identifiers.
        $gombe = $burgerLab[0]['branches'][0]['id'];

        $this->as('owner@shawarmama.test')
            ->getJson("/api/v1/owner/branches/{$gombe}/orders")
            ->assertStatus(404)
            ->assertJsonPath('error.code', 'NOT_FOUND');
    }

    #[Test]
    public function every_live_demo_restaurant_meets_the_go_live_rule_and_its_dishes_count(): void
    {
        // Staging report, S9: live demo restaurants had no papers, contract
        // or payout account, and the dish step read To do.
        $setup = $this->as('owner@burgerlab.test')->getJson(
            '/api/v1/owner/restaurants/'.Restaurant::where('slug', 'burger-lab')->value('public_id').'/setup',
        )->assertOk()->json('data');

        $this->assertTrue($setup['ready']);
        $menu = collect($setup['steps'])->firstWhere('key', 'menu');
        $this->assertTrue($menu['done']);
        $this->assertGreaterThan(0, $menu['count']);

        foreach (Restaurant::where('status', 'active')->get() as $restaurant) {
            $this->assertTrue(app(RestaurantKyc::class)->readyToGoLive($restaurant), "{$restaurant->name} is live without its papers.");
        }
    }

    #[Test]
    public function the_seed_produces_one_item_in_each_availability_state(): void
    {
        $gombe = Branch::whereHas('restaurant', fn ($q) => $q->where('slug', 'burger-lab'))
            ->where('name', 'Gombe')->sole();

        $settings = BranchMenuItem::where('branch_id', $gombe->id)->get();

        foreach ([Availability::Available, Availability::OutOfStockUntilOpen, Availability::Hidden] as $state) {
            $this->assertTrue(
                $settings->contains(fn ($s): bool => $s->availability === $state),
                "No seeded item is {$state->value}"
            );
        }

        $this->assertTrue($settings->contains(fn ($s): bool => $s->isLowOnStock()), 'No low-stock item was seeded.');
    }
}
