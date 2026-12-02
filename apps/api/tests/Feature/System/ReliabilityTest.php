<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Application\Realtime\EventBus;
use App\Domain\Providers\RealtimeTransport;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Driver;
use App\Models\DriverLocation;
use App\Models\IdempotencyKey;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OtpCode;
use App\Models\RealtimeEvent;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Tests\TestCase;

/**
 * Rows 10, 16, 18, 19, 21 and 41 of the backend gap review.
 */
final class ReliabilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function event(User $user, string $label, Carbon $at): RealtimeEvent
    {
        return RealtimeEvent::create([
            'event_id' => (string) Str::uuid(),
            'type' => 'test',
            'audience_type' => 'user',
            'audience_id' => $user->id,
            'payload' => ['label' => $label],
            'created_at' => $at,
        ]);
    }

    private function location(Driver $driver, Carbon $at): DriverLocation
    {
        return DriverLocation::forceCreate([
            'driver_id' => $driver->id, 'lat' => -4.3167, 'lng' => 15.3,
            'h3_cell' => '88838e32c9fffff', 'recorded_at' => $at,
        ]);
    }

    private function labels(array $events): array
    {
        return array_map(fn (array $e) => $e['payload']['label'], $events);
    }

    // --- Row 16: tables that grew forever ------------------------------------

    #[Test]
    public function old_rows_are_pruned_and_recent_ones_kept(): void
    {
        $user = User::factory()->create();

        $old = now()->subDays(40);

        $this->event($user, 'old', $old);
        $this->event($user, 'new', now());

        $staleKey = IdempotencyKey::forceCreate(['key' => 'k-old', 'user_id' => $user->id,
            'endpoint' => 'POST /x', 'request_hash' => str_repeat('a', 64), 'response_status' => 201]);
        $staleKey->forceFill(['created_at' => $old])->save();

        $code = OtpCode::forceCreate(['phone' => '+243850000001', 'purpose' => 'login',
            'code_hash' => 'x', 'expires_at' => $old]);
        $code->forceFill(['created_at' => $old])->save();

        Artisan::call('model:prune');

        $this->assertSame(['new'], RealtimeEvent::all()->map(fn ($e) => $e->payload['label'])->all());
        // This test's own row: other tests' HTTP workers can leave rows of
        // their own behind in the shared database.
        $this->assertFalse(IdempotencyKey::where('key', 'k-old')->exists());
        $this->assertSame(0, OtpCode::count());
    }

    #[Test]
    public function a_drivers_current_position_survives_pruning_however_old(): void
    {
        $driver = Driver::factory()->create();

        // One current-position row per driver (audit NF-060); older positions
        // are history, in their own table with its own limit.
        $ancient = $this->location($driver, now()->subDays(90));

        $driver->forceFill(['current_location_id' => $ancient->id])->save();

        Artisan::call('model:prune');

        $this->assertNotNull(DriverLocation::find($ancient->id), 'The current position was pruned.');
        $this->assertSame($ancient->id, $driver->fresh()->current_location_id);
    }

    // --- Row 18: announced before saved --------------------------------------

    #[Test]
    public function a_rolled_back_change_is_never_pushed(): void
    {
        $pushed = [];
        $this->app->instance(RealtimeTransport::class, new class($pushed) implements RealtimeTransport
        {
            public function __construct(public array &$pushed) {}

            public function publish(string $channel, string $type, array $payload): void
            {
                $this->pushed[] = $type;
            }

            public function name(): string
            {
                return 'recording';
            }

            public function isConfigured(): bool
            {
                return true;
            }
        });
        $this->app->forgetInstance(EventBus::class);

        $user = User::factory()->create();

        try {
            DB::transaction(function () use ($user): void {
                app(EventBus::class)->publish('order.placed', ['id' => 'x'], [['user', $user->id]]);

                throw new RuntimeException('the order failed to save');
            });
        } catch (RuntimeException) {
            // Expected.
        }

        $this->assertSame([], $pushed, 'An event was pushed for a transaction that rolled back.');
        $this->assertSame(0, RealtimeEvent::count());

        DB::transaction(function () use ($user): void {
            app(EventBus::class)->publish('order.placed', ['id' => 'y'], [['user', $user->id]]);
        });

        $this->assertSame(['order.placed'], $pushed);
    }

    // --- Row 19: new clients replayed the whole history ----------------------

    #[Test]
    public function a_client_with_no_cursor_starts_near_now(): void
    {
        $user = User::factory()->owner()->create();

        $this->event($user, 'yesterday', now()->subDay());
        $this->event($user, 'just-now', now()->subMinute());

        $events = $this->actingAs($user)->getJson('/api/v1/events')->assertOk()->json('data.events');

        $this->assertSame(['just-now'], $this->labels($events));
    }

    #[Test]
    public function a_client_with_a_cursor_still_gets_everything_after_it(): void
    {
        $user = User::factory()->owner()->create();

        $first = $this->event($user, 'a', now()->subDay());
        $this->event($user, 'b', now()->subDay());

        $events = $this->actingAs($user)
            ->getJson("/api/v1/events?since={$first->id}")->assertOk()->json('data.events');

        // A reconnecting client must never skip what it missed.
        $this->assertSame(['b'], $this->labels($events));
    }

    // --- Row 21: health ignored Redis ----------------------------------------

    #[Test]
    public function readiness_reports_redis(): void
    {
        $this->getJson('/api/v1/health/ready')->assertJsonPath('data.redis', 'ok');
    }

    #[Test]
    public function readiness_fails_when_redis_is_down_but_liveness_does_not(): void
    {
        Redis::shouldReceive('connection')->andThrow(new RuntimeException('connection refused'));

        $this->getJson('/api/v1/health/ready')
            ->assertStatus(503)
            ->assertJsonPath('data.redis', 'unavailable');

        // Restarting a process will not fix a dependency, so liveness stays up.
        $this->getJson('/api/v1/health/live')->assertOk()->assertJsonPath('data.status', 'alive');
    }

    // --- Row 10: cached browsing, invalidated on change ----------------------

    #[Test]
    public function a_cached_menu_shows_a_price_change_on_the_next_request(): void
    {
        $restaurant = Restaurant::factory()->create();
        $branch = Branch::factory()->create(['restaurant_id' => $restaurant->id]);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '00:00:00', '23:59:00')->create(['branch_id' => $branch->id]);
        }
        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $item = MenuItem::factory()->create(['menu_category_id' => $category->id, 'price_centimes' => 100000]);

        $url = "/api/v1/customer/branches/{$branch->public_id}/menu?lat=-4.3167&lng=15.3";

        $this->getJson($url)->assertJsonPath('data.categories.0.items.0.price_centimes', 100000);

        // Built once, then read from the cache: nothing touches the menu
        // tables on the second request.
        DB::enableQueryLog();
        $this->getJson($url)->assertOk();
        $menuQueries = collect(DB::getQueryLog())->filter(fn ($q) => str_contains($q['query'], 'menu_categories'));
        DB::disableQueryLog();
        $this->assertCount(0, $menuQueries, 'The menu was rebuilt rather than read from the cache.');

        $item->update(['price_centimes' => 125000]);

        $this->getJson($url)->assertJsonPath('data.categories.0.items.0.price_centimes', 125000);
    }

    // --- Row 41: a rollback that deleted orders ------------------------------

    #[Test]
    public function rolling_back_the_address_migration_refuses_rather_than_deleting_orders(): void
    {
        $order = Order::factory()->create();
        $order->forceFill(['customer_address_id' => null])->save();

        $migration = require database_path('migrations/2026_09_29_150000_keep_orders_when_an_address_is_deleted.php');

        try {
            $migration->down();
            $this->fail('The rollback went ahead.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('refuses', $e->getMessage());
        }

        $this->assertNotNull($order->fresh(), 'The rollback deleted an order.');
    }
}
