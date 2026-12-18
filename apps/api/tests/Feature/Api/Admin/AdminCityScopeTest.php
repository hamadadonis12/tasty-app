<?php

declare(strict_types=1);

namespace Tests\Feature\Api\Admin;

use App\Application\Cities\AdminCityScope;
use App\Domain\Accounts\AdminRole;
use App\Models\Branch;
use App\Models\CallSession;
use App\Models\City;
use App\Models\Delivery;
use App\Models\DeliveryChatMessage;
use App\Models\Dispute;
use App\Models\Driver;
use App\Models\DriverPayoutAccount;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\RestaurantDocument;
use App\Models\RestaurantPayoutAccount;
use App\Models\SupportCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * An administrator limited to a city sees that city only (tracker B1):
 * lists leave the others out, and a page about something elsewhere is
 * "not found". An administrator with no city listed sees everything.
 */
final class AdminCityScopeTest extends TestCase
{
    use RefreshDatabase;

    private City $kinshasa;

    private City $lubumbashi;

    private User $everywhere;

    private User $lubumbashiManager;

    /** @var array<string, array{restaurant: Restaurant, branch: Branch, order: Order, delivery: Delivery, driver: Driver}> */
    private array $in = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();

        $this->kinshasa = City::query()->where('is_default', true)->firstOrFail();
        $this->lubumbashi = City::factory()->create(['name' => 'Lubumbashi', 'timezone' => 'Africa/Lubumbashi']);

        foreach (['kinshasa' => $this->kinshasa, 'lubumbashi' => $this->lubumbashi] as $name => $city) {
            $restaurant = Restaurant::factory()->create(['name' => "Grill {$name}", 'city_id' => $city->id]);
            $branch = Branch::factory()->create(['restaurant_id' => $restaurant->id, 'city_id' => $city->id, 'name' => "Branch {$name}"]);
            $order = Order::factory()->ready()->create(['branch_id' => $branch->id]);
            $driver = Driver::factory()->readyInGombe()->create(['city_id' => $city->id]);
            $delivery = Delivery::factory()->forOrder($order)->create();
            $this->in[$name] = compact('restaurant', 'branch', 'order', 'delivery', 'driver');
        }

        $this->everywhere = User::factory()->admin()->create();
        $this->lubumbashiManager = User::factory()->adminWith(AdminRole::CityManager)->create();
        app(AdminCityScope::class)->limit($this->lubumbashiManager, [(int) $this->lubumbashi->id], null);
    }

    private function as(User $user): self
    {
        $this->forgetAuthenticatedUser();

        return $this->actingAs($user);
    }

    #[Test]
    public function orders_list_and_page_stay_in_the_city(): void
    {
        $ids = collect($this->as($this->lubumbashiManager)->getJson('/api/v1/admin/orders')->assertOk()->json('data'))->pluck('id');
        $this->assertSame([$this->in['lubumbashi']['order']->public_id], $ids->all());

        $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/orders/'.$this->in['lubumbashi']['order']->public_id)->assertOk();
        $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/orders/'.$this->in['kinshasa']['order']->public_id)->assertNotFound();

        // The queue of orders waiting for a driver too.
        $waiting = collect($this->as($this->lubumbashiManager)->getJson('/api/v1/admin/orders/awaiting-dispatch')->assertOk()->json('data'))->pluck('id');
        $this->assertNotContains($this->in['kinshasa']['order']->public_id, $waiting->all());

        // Someone who works everywhere sees both.
        $this->assertCount(2, $this->as($this->everywhere)->getJson('/api/v1/admin/orders')->assertOk()->json('data'));
    }

    #[Test]
    public function deliveries_list_page_and_actions_stay_in_the_city(): void
    {
        $ids = collect($this->as($this->lubumbashiManager)->getJson('/api/v1/admin/deliveries')->assertOk()->json('data'))->pluck('id');
        $this->assertSame([$this->in['lubumbashi']['delivery']->public_id], $ids->all());

        $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/deliveries/'.$this->in['lubumbashi']['delivery']->public_id)->assertOk();
        $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/deliveries/'.$this->in['kinshasa']['delivery']->public_id)->assertNotFound();

        // Not cancelled from another city either.
        $this->as($this->lubumbashiManager)->postJson('/api/v1/admin/deliveries/'.$this->in['kinshasa']['delivery']->public_id.'/cancel', ['reason' => 'Not mine'])
            ->assertNotFound();
        $this->assertFalse($this->in['kinshasa']['delivery']->fresh()->stage->isTerminal());

        $this->assertCount(2, $this->as($this->everywhere)->getJson('/api/v1/admin/deliveries')->assertOk()->json('data'));
    }

    #[Test]
    public function drivers_list_page_and_positions_stay_in_the_city(): void
    {
        $ids = collect($this->as($this->lubumbashiManager)->getJson('/api/v1/admin/drivers')->assertOk()->json('data'))->pluck('id');
        $this->assertSame([$this->in['lubumbashi']['driver']->public_id], $ids->all());

        $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/drivers/'.$this->in['kinshasa']['driver']->public_id)->assertNotFound();
        $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/drivers/'.$this->in['kinshasa']['driver']->public_id.'/location')->assertNotFound();
        $this->as($this->lubumbashiManager)->postJson('/api/v1/admin/drivers/'.$this->in['kinshasa']['driver']->public_id.'/kyc', ['decision' => 'suspended', 'reason' => 'Not mine'])
            ->assertNotFound();

        $positions = collect($this->as($this->lubumbashiManager)->getJson('/api/v1/admin/drivers/live-locations')->assertOk()->json('data'))->pluck('driver_id');
        $this->assertSame([$this->in['lubumbashi']['driver']->public_id], $positions->all());

        $this->assertCount(2, $this->as($this->everywhere)->getJson('/api/v1/admin/drivers')->assertOk()->json('data'));
    }

    #[Test]
    public function restaurants_list_page_and_status_stay_in_the_city(): void
    {
        $ids = collect($this->as($this->lubumbashiManager)->getJson('/api/v1/admin/restaurants')->assertOk()->json('data'))->pluck('id');
        $this->assertSame([$this->in['lubumbashi']['restaurant']->public_id], $ids->all());

        $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/restaurants/'.$this->in['kinshasa']['restaurant']->public_id)->assertNotFound();
        $this->as($this->lubumbashiManager)->postJson('/api/v1/admin/restaurants/'.$this->in['kinshasa']['restaurant']->public_id.'/status', ['status' => 'suspended', 'reason' => 'Not mine'])
            ->assertNotFound();

        $this->assertCount(2, $this->as($this->everywhere)->getJson('/api/v1/admin/restaurants')->assertOk()->json('data'));
    }

    #[Test]
    public function the_live_map_shows_only_the_city(): void
    {
        $map = $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/live-operations')->assertOk();

        $this->assertSame([$this->in['lubumbashi']['delivery']->public_id], collect($map->json('data.orders'))->pluck('delivery_id')->all());
        $this->assertSame([$this->in['lubumbashi']['driver']->public_id], collect($map->json('data.drivers'))->pluck('driver_id')->all());
        $map->assertJsonPath('data.counts.active', 1)->assertJsonPath('data.counts.online_drivers', 1);

        $this->as($this->everywhere)->getJson('/api/v1/admin/live-operations')->assertOk()
            ->assertJsonPath('data.counts.active', 2)->assertJsonPath('data.counts.online_drivers', 2);
    }

    #[Test]
    public function support_cases_stay_in_the_city(): void
    {
        $here = SupportCase::factory()->create(['city_id' => $this->lubumbashi->id]);
        $there = SupportCase::factory()->create(['city_id' => $this->kinshasa->id]);

        $ids = collect($this->as($this->lubumbashiManager)->getJson('/api/v1/admin/support/cases')->assertOk()->json('data'))->pluck('id');
        $this->assertContains($here->public_id, $ids->all());
        $this->assertNotContains($there->public_id, $ids->all());

        $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/support/cases/'.$there->public_id)->assertNotFound();
    }

    #[Test]
    public function figures_that_cover_every_city_are_refused_rather_than_shown(): void
    {
        $finance = User::factory()->adminWith(AdminRole::Finance)->create();
        app(AdminCityScope::class)->limit($finance, [(int) $this->lubumbashi->id], null);

        $this->as($finance)->getJson('/api/v1/admin/finance/overview')->assertForbidden();
        $this->as($this->everywhere)->getJson('/api/v1/admin/finance/overview')->assertOk();
    }

    #[Test]
    public function the_dashboard_shows_the_managers_city_and_no_other(): void
    {
        $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/dashboard')->assertOk()
            ->assertJsonPath('data.city', $this->lubumbashi->public_id)
            ->assertJsonPath('data.deliveries.unassigned', 1)
            // Restaurants today: the city's own only.
            ->assertJsonIsArray('data.restaurants_today');

        $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/dashboard?city_id='.$this->kinshasa->public_id)->assertNotFound();
    }

    #[Test]
    public function the_overview_page_shows_the_managers_city_and_no_other(): void
    {
        // Security review: GET /admin/dashboard/summary added every city's
        // figures, late orders and escalations for a city manager.
        $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/dashboard/summary')->assertOk()
            ->assertJsonPath('data.live.active_orders', 1);
        $this->as($this->everywhere)->getJson('/api/v1/admin/dashboard/summary')->assertOk()
            ->assertJsonPath('data.live.active_orders', 2);

        $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/dashboard/summary?city_id='.$this->kinshasa->public_id)->assertNotFound();
    }

    #[Test]
    public function an_orders_chat_and_calls_stay_in_the_city(): void
    {
        foreach (['kinshasa', 'lubumbashi'] as $name) {
            $delivery = $this->in[$name]['delivery'];
            DeliveryChatMessage::factory()->create(['delivery_id' => $delivery->id, 'sender_user_id' => $this->everywhere->id, 'body' => "Hello from {$name}"]);
            CallSession::factory()->create(['delivery_id' => $delivery->id, 'driver_id' => $this->in[$name]['driver']->id]);
        }

        $chat = fn (string $name) => $this->as($this->lubumbashiManager)
            ->getJson('/api/v1/admin/orders/'.$this->in[$name]['order']->public_id.'/chat')->assertOk()->json('data.messages');
        $calls = fn (string $name) => $this->as($this->lubumbashiManager)
            ->getJson('/api/v1/admin/orders/'.$this->in[$name]['order']->public_id.'/calls')->assertOk()->json('data');

        $this->assertCount(1, $chat('lubumbashi'));
        $this->assertSame([], $chat('kinshasa'));
        $this->assertCount(1, $calls('lubumbashi'));
        $this->assertSame([], $calls('kinshasa'));

        $this->assertCount(1, $this->as($this->everywhere)
            ->getJson('/api/v1/admin/orders/'.$this->in['kinshasa']['order']->public_id.'/chat')->assertOk()->json('data.messages'));
    }

    #[Test]
    public function restaurant_papers_payout_accounts_and_photos_stay_in_the_city(): void
    {
        // Security review: a city manager listed, opened and approved other
        // cities' restaurant papers, and changed their photos.
        $doc = [];
        foreach (['kinshasa', 'lubumbashi'] as $name) {
            $doc[$name] = RestaurantDocument::factory()->create(['restaurant_id' => $this->in[$name]['restaurant']->id]);
            RestaurantPayoutAccount::factory()->create(['restaurant_id' => $this->in[$name]['restaurant']->id]);
        }

        $ids = collect($this->as($this->lubumbashiManager)->getJson('/api/v1/admin/restaurant-kyc/documents')->assertOk()->json('data'))->pluck('id');
        $this->assertSame([$doc['lubumbashi']->public_id], $ids->all());
        $this->assertCount(1, $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/restaurant-kyc/payout-accounts')->assertOk()->json('data'));
        $this->assertCount(2, $this->as($this->everywhere)->getJson('/api/v1/admin/restaurant-kyc/payout-accounts')->assertOk()->json('data'));

        $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/restaurant-kyc/documents/'.$doc['kinshasa']->public_id.'/file')->assertNotFound();
        $this->as($this->lubumbashiManager)->postJson('/api/v1/admin/restaurant-kyc/documents/'.$doc['kinshasa']->public_id.'/review', ['decision' => 'rejected', 'reason' => 'No'])->assertNotFound();
        $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/restaurant-kyc/restaurants/'.$this->in['kinshasa']['restaurant']->public_id)->assertNotFound();
        $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/restaurant-kyc/restaurants/'.$this->in['lubumbashi']['restaurant']->public_id)->assertOk();
        $this->assertSame('pending', $doc['kinshasa']->fresh()->status);

        $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/restaurants/'.$this->in['kinshasa']['restaurant']->public_id.'/images')->assertNotFound();
        $this->as($this->lubumbashiManager)->deleteJson('/api/v1/admin/branches/'.$this->in['kinshasa']['branch']->public_id.'/cover')->assertNotFound();
        $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/restaurants/'.$this->in['lubumbashi']['restaurant']->public_id.'/images')->assertOk();
    }

    #[Test]
    public function drivers_payout_accounts_stay_in_the_city(): void
    {
        foreach (['kinshasa', 'lubumbashi'] as $name) {
            DriverPayoutAccount::factory()->create(['driver_id' => $this->in[$name]['driver']->id]);
        }

        $this->assertCount(1, $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/drivers/payout-accounts')->assertOk()->json('data'));
        $this->assertCount(2, $this->as($this->everywhere)->getJson('/api/v1/admin/drivers/payout-accounts')->assertOk()->json('data'));
        $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/drivers/'.$this->in['kinshasa']['driver']->public_id.'/payout-accounts')->assertNotFound();
        $this->as($this->lubumbashiManager)->getJson('/api/v1/admin/drivers/'.$this->in['lubumbashi']['driver']->public_id.'/payout-accounts')->assertOk();
    }

    #[Test]
    public function problem_reports_and_support_refunds_stay_in_the_city(): void
    {
        // Security review: a support agent limited to a city read and
        // settled other cities' problem reports and could refund their orders.
        $agent = User::factory()->adminWith(AdminRole::SupportAgent)->create();
        app(AdminCityScope::class)->limit($agent, [(int) $this->lubumbashi->id], null);
        $dispute = [];
        foreach (['kinshasa', 'lubumbashi'] as $name) {
            $dispute[$name] = Dispute::factory()->create(['order_id' => $this->in[$name]['order']->id]);
        }

        $ids = collect($this->as($agent)->getJson('/api/v1/admin/disputes')->assertOk()->json('data'))->pluck('id');
        $this->assertSame([$dispute['lubumbashi']->public_id], $ids->all());
        $this->as($agent)->getJson('/api/v1/admin/disputes/'.$dispute['kinshasa']->public_id)->assertNotFound();
        $this->as($agent)->getJson('/api/v1/admin/disputes/'.$dispute['lubumbashi']->public_id)->assertOk();

        $this->as($agent)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson('/api/v1/admin/orders/'.$this->in['kinshasa']['order']->public_id.'/support-refund', ['reason' => 'Cold food again'])
            ->assertNotFound();
    }
}
