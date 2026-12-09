<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Application\Drivers\LocationPartitions;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Drivers\KycStatus;
use App\Domain\Menus\Availability;
use App\Domain\Orders\OrderStatus;
use App\Domain\Promotions\PromotionPlacement;
use App\Domain\Promotions\PromotionState;
use App\Domain\Restaurants\RestaurantStatus;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Driver;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Rows 34-44 of the gap review, and guards that keep them fixed.
 *
 * The first three tests look at the schema as a whole rather than at one
 * table, so a migration written next year that forgets an index, uses a
 * zone-less timestamp, or adds an enum case without widening its database
 * rule fails here instead of in production.
 */
final class SchemaRulesTest extends TestCase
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

    // --- Guards --------------------------------------------------------------

    #[Test]
    public function every_foreign_key_has_an_index_that_covers_all_rows(): void
    {
        $missing = DB::select("
            select c.conrelid::regclass::text as tbl, a.attname as col
              from pg_constraint c
              join pg_attribute a on a.attrelid = c.conrelid and a.attnum = c.conkey[1]
             where c.contype = 'f' and array_length(c.conkey, 1) = 1
               and not exists (
                   select 1 from pg_index i
                    where i.indrelid = c.conrelid and i.indkey[0] = c.conkey[1] and i.indpred is null)
        ");

        $this->assertSame([], array_map(fn ($r) => "{$r->tbl}.{$r->col}", $missing),
            'Foreign keys without an index - every lookup and every parent delete scans the table.');
    }

    #[Test]
    public function no_timestamp_column_is_missing_its_zone(): void
    {
        $naive = DB::select("
            select table_name || '.' || column_name as col
              from information_schema.columns
             where table_schema = current_schema() and data_type = 'timestamp without time zone'
        ");

        $this->assertSame([], array_column($naive, 'col'), 'Use timestampsTz()/timestampTz() in new migrations.');
    }

    #[Test]
    public function the_database_knows_every_value_the_enums_can_write(): void
    {
        foreach ([
            'orders_status_known' => OrderStatus::cases(),
            'deliveries_stage_known' => DeliveryStage::cases(),
            'restaurants_status_known' => RestaurantStatus::cases(),
            'drivers_kyc_status_known' => KycStatus::cases(),
            'promotions_state_known' => PromotionState::cases(),
            'promotions_placement_known' => PromotionPlacement::cases(),
            'branch_menu_items_availability_known' => Availability::cases(),
        ] as $constraint => $cases) {
            $definition = DB::selectOne('select pg_get_constraintdef(oid) as def from pg_constraint where conname = ?', [$constraint])->def;

            foreach ($cases as $case) {
                $this->assertStringContainsString("'{$case->value}'", $definition,
                    "{$case->value} was added to an enum without a migration widening {$constraint}.");
            }
        }
    }

    // --- Rules the database now enforces itself ------------------------------

    #[Test]
    public function the_database_refuses_values_no_code_should_write(): void
    {
        $branch = Branch::factory()->create();
        $item = MenuItem::factory()->create();

        foreach ([
            fn () => DB::table('menu_items')->where('id', $item->id)->update(['price_centimes' => -1]),
            fn () => DB::table('orders')->where('id', Order::factory()->create()->id)->update(['status' => 'teleported']),
            fn () => BranchHour::forceCreate(['branch_id' => $branch->id, 'weekday' => 9, 'opens_at' => '09:00', 'closes_at' => '10:00']),
            fn () => DB::table('branch_menu_items')->insert(['branch_id' => $branch->id, 'menu_item_id' => $item->id,
                'availability' => 'available', 'stock_count' => -3, 'created_at' => now(), 'updated_at' => now()]),
        ] as $index => $write) {
            try {
                DB::transaction($write);
                $this->fail("Write #{$index} was accepted.");
            } catch (QueryException $e) {
                $this->assertStringContainsString('check constraint', $e->getMessage());
            }
        }
    }

    #[Test]
    public function money_no_longer_overflows_at_twenty_one_million_francs(): void
    {
        // 2^31 centimes is 21,474,836.47 FC - one large catering order.
        $order = Order::factory()->create(['subtotal_centimes' => 5_000_000_000, 'total_centimes' => 5_000_000_000]);

        $this->assertSame(5_000_000_000, (int) $order->fresh()->total_centimes);
    }

    #[Test]
    public function an_email_is_one_account_however_it_is_capitalised(): void
    {
        User::factory()->create(['email' => 'Didier@BurgerLab.test']);

        $this->assertDatabaseHas('users', ['email' => 'didier@burgerlab.test']);

        $this->expectException(QueryException::class);

        // Written past the model, so only the database stands in the way.
        DB::table('users')->insert([
            'name' => 'Imposter', 'email' => 'DIDIER@burgerlab.test', 'password' => 'x',
            'public_id' => (string) Str::uuid(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    #[Test]
    public function signing_in_ignores_the_capitalisation_of_the_address(): void
    {
        User::factory()->owner()->create(['email' => 'owner@burgerlab.test', 'password' => 'kitchen-open-2026']);

        $this->postJson('/api/v1/auth/login', [
            'identifier' => 'Owner@BurgerLab.TEST', 'password' => 'kitchen-open-2026', 'device_name' => 'portal',
        ])->assertOk();
    }

    #[Test]
    public function an_order_carries_the_currency_its_restaurant_prices_in(): void
    {
        $order = Order::factory()->create();

        $this->assertSame('CDF', $order->fresh()->currency);

        $this->expectException(QueryException::class);
        DB::table('orders')->where('id', $order->id)->update(['currency' => 'EUR']);
    }

    // --- Position history -----------------------------------------------------

    #[Test]
    public function every_fix_is_history_but_only_a_newer_one_moves_the_driver(): void
    {
        $driver = Driver::factory()->readyInGombe()->create();
        app(LocationPartitions::class)->maintain();

        $this->actingAs($driver->user)->postJson('/api/v1/driver/location', [
            'lat' => -4.3167, 'lng' => 15.3, 'recorded_at' => now()->toIso8601String(),
        ])->assertOk();

        // A buffered fix from ten minutes ago, sent late after a dead zone.
        $this->actingAs($driver->user)->postJson('/api/v1/driver/location', [
            'lat' => -4.40, 'lng' => 15.40, 'recorded_at' => now()->subMinutes(10)->toIso8601String(),
        ])->assertOk();

        $current = $driver->fresh()->currentLocation;
        $this->assertEqualsWithDelta(-4.3167, (float) $current->lat, 0.0001, 'A late fix moved the driver backwards.');

        // Both are kept as history, and the current row was updated in place
        // rather than multiplied.
        $this->assertSame(2, DB::table('driver_location_history')->where('driver_id', $driver->id)->count());
        $this->assertSame(1, DB::table('driver_locations')->where('driver_id', $driver->id)->count());
    }

    #[Test]
    public function history_partitions_are_created_ahead_and_dropped_whole_when_expired(): void
    {
        $partitions = app(LocationPartitions::class);

        // Years ahead of the real date: the migrations already made the
        // partitions around today, so a fixed date in the recent past stopped
        // seeing its partition "created" once the calendar reached it.
        $start = Carbon::now('UTC')->addYears(3)->startOfMonth()->setTime(12, 0);
        Carbon::setTestNow($start);
        $partitions->maintain();

        $driver = Driver::factory()->create();
        DB::table('driver_location_history')->insert([
            'driver_id' => $driver->id, 'lat' => -4.3, 'lng' => 15.3, 'h3_cell' => '88838e32c9fffff',
            'recorded_at' => $start->copy()->setTime(8, 0)->toDateTimeString().'+00', 'created_at' => now(),
        ]);

        // Thirty-five days on, that day's partition is gone - and its row with it.
        $later = $start->copy()->addDays(35);
        Carbon::setTestNow($later);
        $result = $partitions->maintain();

        $this->assertContains('driver_location_history_'.$start->format('Ymd'), $result['dropped']);
        $this->assertContains('driver_location_history_'.$later->copy()->addDays(3)->format('Ymd'), $result['created']);
        $this->assertSame(0, DB::table('driver_location_history')->count());
    }

    #[Test]
    public function a_fix_dated_outside_every_partition_is_still_accepted(): void
    {
        $driver = Driver::factory()->create();

        // A phone whose clock thinks it is 1999.
        DB::table('driver_location_history')->insert([
            'driver_id' => $driver->id, 'lat' => -4.3, 'lng' => 15.3, 'h3_cell' => '88838e32c9fffff',
            'recorded_at' => '1999-01-01 00:00:00+00', 'created_at' => now(),
        ]);

        $this->assertSame(1, DB::table('driver_location_history_default')->count());
    }

    #[Test]
    public function migrations_write_their_allowed_values_out_rather_than_reading_todays_code(): void
    {
        // Audit NF-061: a migration that reads an enum gives a fresh database
        // different rules from an upgraded one once the enum changes.
        foreach (glob(database_path('migrations/*.php')) ?: [] as $file) {
            $code = (string) file_get_contents($file);

            $this->assertDoesNotMatchRegularExpression('/use App\\\\(Domain|Models)\\\\|::cases\(\)/', $code, basename($file).' reads application code for its values.');
        }
    }
}
