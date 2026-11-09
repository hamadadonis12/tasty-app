<?php

declare(strict_types=1);

namespace Tests\Feature\Dispatch;

use App\Models\Branch;
use App\Models\Delivery;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\Order;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Two drivers accepting the same delivery at the same instant.
 *
 * This test uses two real PostgreSQL connections with genuinely overlapping
 * transactions, driven asynchronously so the second writer is still inside its
 * transaction while the first commits. That is the only arrangement that
 * proves anything here: a sequential test, or one with a mocked database,
 * would pass against code that has no concurrency control at all.
 *
 * It also cannot use RefreshDatabase, because that wraps each test in a
 * transaction that a second connection could never see. DatabaseTruncation
 * commits, at the cost of being slower.
 */
final class ConcurrentAcceptanceTest extends TestCase
{
    use DatabaseTruncation;

    protected function beforeTruncatingDatabase(): void
    {
        $this->allowAuditTruncation();
    }

    protected function afterTruncatingDatabase(): void
    {
        $this->restoreAuditTruncationGuard();
    }

    /**
     * Leave the database as this class found it.
     *
     * DatabaseTruncation clears tables *before* each of its own tests, but
     * nothing clears up after the last one - and unlike RefreshDatabase these
     * writes are committed, so they survive into every test that runs
     * afterwards. That showed up as a dispatch test seeing a driver it never
     * created, which is a confusing failure a long way from its cause.
     */
    protected function tearDown(): void
    {
        $this->allowAuditTruncation();
        DB::statement('truncate table users, restaurants, delivery_zones restart identity cascade');
        $this->restoreAuditTruncationGuard();

        parent::tearDown();
    }

    private function dsn(): string
    {
        $c = config('database.connections.pgsql');

        return sprintf(
            'host=%s port=%s dbname=%s user=%s password=%s',
            $c['host'], $c['port'], $c['database'], $c['username'], $c['password']
        );
    }

    /**
     * @return array{0: Delivery, 1: DispatchOffer, 2: DispatchOffer}
     */
    private function twoOffersOnOneDelivery(): array
    {
        $this->seedRoles();

        $branch = Branch::factory()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $branch->id]);

        $first = Driver::factory()->readyInGombe()->create();
        $second = Driver::factory()->readyInGombe()->create();

        $delivery = Delivery::create([
            'order_id' => $order->id,
            'stage' => 'offerPending',
            'branch_h3' => $branch->h3_cell,
            'customer_h3' => $order->address->h3_cell,
            'payout_centimes' => 250000,
        ]);

        $make = fn (Driver $d, int $rank): DispatchOffer => DispatchOffer::create([
            'delivery_id' => $delivery->id,
            'driver_id' => $d->id,
            'status' => 'offered',
            'rank' => $rank,
            'expires_at' => now()->addSeconds(45),
            'offered_at' => now(),
        ]);

        return [$delivery, $make($first, 1), $make($second, 2)];
    }

    /**
     * Race two claims and report what happened, always cleaning up.
     *
     * The cleanup has to be unconditional. An assertion that fires while a
     * transaction is still open leaves the connection idle-in-transaction, and
     * the next test's TRUNCATE then blocks on it forever - which is a hung
     * suite rather than a failed test, and far harder to read.
     *
     * A statement_timeout on the second connection is the second belt: if the
     * block never lifts, it errors out instead of stopping the run.
     *
     * @return array{blocked: bool, sqlstate: ?string, affected_a: int}
     */
    private function race(DispatchOffer $offerA, DispatchOffer $offerB): array
    {
        $a = pg_connect($this->dsn());
        $b = pg_connect($this->dsn(), PGSQL_CONNECT_FORCE_NEW);

        try {
            /*
             * Both raw connections must sit in UTC, for the same reason the
             * application's connection does: the schema stores naive UTC in
             * `timestamp` columns, and a session inheriting the machine's zone
             * makes every expires_at comparison wrong by the local offset.
             * On this machine that silently made every offer look expired.
             */
            pg_query($a, "set time zone 'UTC'");
            pg_query($b, "set time zone 'UTC'");
            pg_query($b, 'set statement_timeout = 10000');

            pg_query($a, 'BEGIN');
            pg_query($b, 'BEGIN');

            $resultA = pg_query($a, $this->claimSql($offerA));
            $affectedA = pg_affected_rows($resultA);

            /*
             * B claims a different row, so the two do not collide on a row
             * lock. What stops B is the partial unique index
             * one_accepted_offer_per_delivery, which blocks on A's pending
             * entry - and that is why this is asynchronous. A synchronous
             * query would wedge the test process here, and A could never
             * commit to release it.
             */
            pg_send_query($b, $this->claimSql($offerB));

            usleep(250_000);
            $blocked = pg_connection_busy($b);

            pg_query($a, 'COMMIT');

            $resultB = pg_get_result($b);
            $sqlstate = pg_result_error_field($resultB, PGSQL_DIAG_SQLSTATE);

            return ['blocked' => $blocked, 'sqlstate' => $sqlstate, 'affected_a' => $affectedA];
        } finally {
            @pg_query($b, 'ROLLBACK');
            @pg_query($a, 'ROLLBACK');
            @pg_close($a);
            @pg_close($b);
        }
    }

    /**
     * The claim, exactly as OfferAcceptance issues it.
     */
    private function claimSql(DispatchOffer $offer): string
    {
        return sprintf(
            "update dispatch_offers set status = 'accepted', responded_at = now(), updated_at = now()
             where id = %d and status = 'offered' and expires_at > now()",
            $offer->id
        );
    }

    #[Test]
    public function two_simultaneous_acceptances_produce_exactly_one_winner(): void
    {
        [$delivery, $offerA, $offerB] = $this->twoOffersOnOneDelivery();

        $outcome = $this->race($offerA, $offerB);

        $this->assertSame(1, $outcome['affected_a'], 'The first claim should succeed.');

        $this->assertTrue(
            $outcome['blocked'],
            'The second acceptance should have been blocked by the unique index while the first was uncommitted. '
            .'If it was not, the two never actually overlapped and this test proves nothing.'
        );

        // 23505 is unique_violation. This is the concurrency control working.
        $this->assertSame('23505', $outcome['sqlstate'], 'The second acceptance must be refused by the database.');

        $accepted = DB::table('dispatch_offers')
            ->where('delivery_id', $delivery->id)
            ->where('status', 'accepted')
            ->get();

        $this->assertCount(1, $accepted, 'Exactly one offer may end up accepted.');
        $this->assertSame($offerA->id, (int) $accepted->first()->id);
    }

    #[Test]
    public function the_delivery_ends_with_one_driver_and_one_assignment(): void
    {
        [$delivery, $offerA, $offerB] = $this->twoOffersOnOneDelivery();

        $this->race($offerA, $offerB);

        $winner = DispatchOffer::where('delivery_id', $delivery->id)->where('status', 'accepted')->sole();

        $this->assertSame($offerA->driver_id, $winner->driver_id);
        $this->assertSame('offered', $offerB->fresh()->status, 'The loser keeps its original state.');
    }

    #[Test]
    public function the_unique_index_also_stops_a_second_acceptance_arriving_later(): void
    {
        [$delivery, $offerA, $offerB] = $this->twoOffersOnOneDelivery();

        DB::table('dispatch_offers')->where('id', $offerA->id)->update(['status' => 'accepted']);

        // Not a race this time - simply a second attempt after the fact. The
        // same index refuses it, so the guarantee does not depend on timing.
        try {
            DB::table('dispatch_offers')->where('id', $offerB->id)->update(['status' => 'accepted']);
            $this->fail('A second accepted offer for the same delivery must be impossible.');
        } catch (QueryException $e) {
            $this->assertSame('23505', $e->errorInfo[0]);
        }
    }

    #[Test]
    public function the_database_refuses_a_driver_two_active_deliveries(): void
    {
        $this->seedRoles();

        $branch = Branch::factory()->create();
        $driver = Driver::factory()->readyInGombe()->create();

        $make = function () use ($branch, $driver): Delivery {
            $order = Order::factory()->ready()->create(['branch_id' => $branch->id]);

            return Delivery::create([
                'order_id' => $order->id,
                'driver_id' => $driver->id,
                'stage' => 'toRestaurant',
                'branch_h3' => $branch->h3_cell,
                'customer_h3' => $order->address->h3_cell,
                'payout_centimes' => 250000,
            ]);
        };

        $make();

        // One active delivery per driver, enforced by a partial unique index
        // rather than an application check - because a check and a write are
        // two steps, and the gap between them is where the double assignment
        // lands.
        try {
            $make();
            $this->fail('A driver must not hold two active deliveries.');
        } catch (QueryException $e) {
            $this->assertSame('23505', $e->errorInfo[0]);
        }
    }

    #[Test]
    public function a_completed_delivery_frees_the_driver_for_the_next_one(): void
    {
        $this->seedRoles();

        $branch = Branch::factory()->create();
        $driver = Driver::factory()->readyInGombe()->create();

        $first = Order::factory()->ready()->create(['branch_id' => $branch->id]);
        $delivery = Delivery::create([
            'order_id' => $first->id,
            'driver_id' => $driver->id,
            'stage' => 'toRestaurant',
            'branch_h3' => $branch->h3_cell,
            'customer_h3' => $first->address->h3_cell,
            'payout_centimes' => 250000,
        ]);

        $delivery->forceFill(['stage' => 'delivered', 'delivered_at' => now()])->save();

        // The partial index excludes terminal stages, so the same driver can
        // take another job immediately.
        $second = Order::factory()->ready()->create(['branch_id' => $branch->id]);
        $next = Delivery::create([
            'order_id' => $second->id,
            'driver_id' => $driver->id,
            'stage' => 'assigned',
            'branch_h3' => $branch->h3_cell,
            'customer_h3' => $second->address->h3_cell,
            'payout_centimes' => 250000,
        ]);

        $this->assertNotNull($next->id);
    }
}
