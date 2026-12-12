<?php

declare(strict_types=1);

namespace Tests\Feature\Dispatch;

use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Orders\LateCancellation;
use App\Application\Orders\OrderStateMachine;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\Order;
use App\Models\User;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;
use Throwable;

/**
 * A driver accepting an offer while the order is being cancelled (audit G-97).
 *
 * Acceptance took the offer, then the delivery, then the order; cancellation
 * took the order, then the delivery. Run at the same moment, each waited for
 * the other's lock, PostgreSQL broke the deadlock by failing one of them, and
 * that person saw a server error. Both now take the delivery first.
 *
 * The lock-order tests read the statements each path issues. The race test
 * runs both paths at once in two processes on two real connections, each
 * pausing right after its first lock, which is exactly the interleaving that
 * deadlocked before.
 */
final class AcceptVersusCancelTest extends TestCase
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

    protected function tearDown(): void
    {
        $this->allowAuditTruncation();
        DB::statement('truncate table users, restaurants, delivery_zones restart identity cascade');
        $this->restoreAuditTruncationGuard();

        parent::tearDown();
    }

    /** @return array{0: Order, 1: DispatchOffer, 2: Driver} */
    private function offeredOrder(): array
    {
        $this->seedRoles();
        $order = Order::factory()->ready()->create(['branch_id' => Branch::factory()->create()->id]);
        $driver = Driver::factory()->readyInGombe()->create();
        $delivery = app(DispatchService::class)->dispatch($order);

        return [$order, $delivery->offers()->sole(), $driver];
    }

    /**
     * The tables each statement locks or writes, in order, while $work runs.
     *
     * @return list<string>
     */
    private function lockSequence(Closure $work): array
    {
        $tables = [];
        DB::listen(function (QueryExecuted $q) use (&$tables): void {
            $sql = strtolower($q->sql);
            if (preg_match('/^select .* from "(deliveries|orders|dispatch_offers|drivers)".* for update/s', $sql, $m)
                || preg_match('/^update "(deliveries|orders|dispatch_offers|drivers)"/', $sql, $m)) {
                $tables[] = $m[1];
            }
        });

        $work();

        // First appearance of each, which is when its lock is taken.
        return array_values(array_unique($tables));
    }

    #[Test]
    public function acceptance_locks_the_delivery_before_the_offer_and_the_order(): void
    {
        [, $offer, $driver] = $this->offeredOrder();

        $sequence = $this->lockSequence(fn () => app(OfferAcceptance::class)->accept($offer, $driver));

        $this->assertSame('deliveries', $sequence[0]);
        $this->assertLessThan(array_search('orders', $sequence, true), array_search('dispatch_offers', $sequence, true) ?: 0);
    }

    #[Test]
    public function cancellation_locks_the_delivery_before_the_order(): void
    {
        [$order] = $this->offeredOrder();

        $sequence = $this->lockSequence(fn () => app(OrderStateMachine::class)->transition($order, OrderStatus::Cancelled, null, 'Customer called'));

        $this->assertSame(['deliveries', 'orders', 'dispatch_offers', 'drivers'], array_slice($sequence, 0, 4));
    }

    #[Test]
    public function a_late_cancellation_by_the_customer_takes_the_same_order(): void
    {
        [$order] = $this->offeredOrder();
        Delivery::where('order_id', $order->id)->update(['dropoff_eta_at' => now()->subMinutes(60)]);
        $customer = User::factory()->create();

        $sequence = $this->lockSequence(fn () => app(LateCancellation::class)->cancel($order->fresh(), $customer));

        $this->assertSame(['deliveries', 'orders', 'dispatch_offers', 'drivers'], array_slice($sequence, 0, 4));
    }

    #[Test]
    public function an_admin_cancelling_the_delivery_takes_the_same_order(): void
    {
        [, $offer, $driver] = $this->offeredOrder();
        $delivery = app(OfferAcceptance::class)->accept($offer, $driver);
        $admin = User::factory()->admin()->create();

        $sequence = $this->lockSequence(fn () => app(DeliveryStateMachine::class)->cancel($delivery, $admin, 'Restaurant closed'));

        $this->assertSame('deliveries', $sequence[0]);
        $this->assertLessThan(array_search('orders', $sequence, true), 0);
    }

    /**
     * Runs $work in a child process on its own connection and returns what
     * happened: "ok", a domain error code, or the database error.
     */
    private function inChild(Closure $work, string $pauseAfter): int
    {
        $pid = pcntl_fork();
        $this->assertNotSame(-1, $pid, 'fork failed');

        if ($pid !== 0) {
            return $pid;
        }

        $outcome = 'ok';
        try {
            // A connection of its own. The parent's is left alone (closing
            // it here would end the parent's session).
            config(['database.connections.child' => config('database.connections.pgsql')]);
            DB::setDefaultConnection('child');

            // Pause right after the first lock, so the other process takes
            // its first lock meanwhile: the interleaving that deadlocked.
            $paused = false;
            DB::connection('child')->listen(function (QueryExecuted $q) use (&$paused, $pauseAfter): void {
                if (! $paused && str_contains(strtolower($q->sql), 'for update') && str_contains($q->sql, "\"{$pauseAfter}\"")) {
                    $paused = true;
                    usleep(400_000);
                }
            });

            $work();
        } catch (DomainException $e) {
            $outcome = 'domain:'.$e->errorCode->value;
        } catch (Throwable $e) {
            $outcome = 'error:'.$e->getMessage();
        }

        file_put_contents(sys_get_temp_dir().'/accept-cancel-'.getmypid(), $outcome);

        // Straight out: no PHPUnit shutdown, no destructors touching the
        // connections inherited from the parent.
        posix_kill(getmypid(), SIGKILL);

        return 0;
    }

    private function outcomeOf(int $pid): string
    {
        pcntl_waitpid($pid, $status);
        $file = sys_get_temp_dir().'/accept-cancel-'.$pid;
        $outcome = is_file($file) ? (string) file_get_contents($file) : 'no outcome';
        @unlink($file);

        return $outcome;
    }

    #[Test]
    public function a_driver_accepting_while_the_order_is_cancelled_never_deadlocks(): void
    {
        foreach (range(1, 3) as $round) {
            [$order, $offer, $driver] = $this->offeredOrder();

            $accept = $this->inChild(fn () => app(OfferAcceptance::class)->accept($offer, $driver), 'deliveries');
            usleep(100_000);
            $cancel = $this->inChild(fn () => app(OrderStateMachine::class)->transition($order, OrderStatus::Cancelled, null, 'Customer called'), 'deliveries');

            $accepted = $this->outcomeOf($accept);
            $cancelled = $this->outcomeOf($cancel);

            $this->assertSame('ok', $cancelled, "Round {$round}: the cancellation failed: {$cancelled}");
            $this->assertContains($accepted, ['ok', 'domain:OFFER_EXPIRED', 'domain:OFFER_TAKEN_BY_ANOTHER_DRIVER', 'domain:OFFER_NO_LONGER_ELIGIBLE'], "Round {$round}: {$accepted}");
            $this->assertStringNotContainsString('deadlock', $accepted);

            // Whatever the order of events, the end state is consistent.
            $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
            $this->assertSame(DeliveryStage::Cancelled, Delivery::where('order_id', $order->id)->sole()->stage);
            $this->assertSame(0, DispatchOffer::where('status', 'offered')->count());

            $this->tearDownRound();
        }
    }

    /**
     * The customer cancelling a very late order (plan S4) while a driver
     * accepts it: the same lock order as any cancellation, and the late
     * rule, read on the locked rows, holds whichever lands first - an order
     * accepted a moment earlier is still not picked up.
     */
    #[Test]
    public function a_driver_accepting_while_the_customer_cancels_a_late_order_never_deadlocks(): void
    {
        foreach (range(1, 3) as $round) {
            [$order, $offer, $driver] = $this->offeredOrder();
            $customer = User::factory()->create();
            // Its arrival window ended well over 20 minutes ago.
            Delivery::where('order_id', $order->id)->update(['dropoff_eta_at' => now()->subMinutes(60)]);
            $this->assertTrue(app(LateCancellation::class)->allows($order->fresh()));

            $accept = $this->inChild(fn () => app(OfferAcceptance::class)->accept($offer, $driver), 'deliveries');
            usleep(100_000);
            $cancel = $this->inChild(fn () => app(LateCancellation::class)->cancel(Order::findOrFail($order->id), $customer), 'deliveries');

            $accepted = $this->outcomeOf($accept);
            $cancelled = $this->outcomeOf($cancel);

            $this->assertSame('ok', $cancelled, "Round {$round}: the late cancellation failed: {$cancelled}");
            $this->assertContains($accepted, ['ok', 'domain:OFFER_EXPIRED', 'domain:OFFER_TAKEN_BY_ANOTHER_DRIVER', 'domain:OFFER_NO_LONGER_ELIGIBLE'], "Round {$round}: {$accepted}");
            $this->assertStringNotContainsString('deadlock', $accepted);

            $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
            $this->assertSame('late_order', $order->fresh()->cancellation_code);
            $this->assertSame(DeliveryStage::Cancelled, Delivery::where('order_id', $order->id)->sole()->stage);
            $this->assertSame(0, DispatchOffer::where('status', 'offered')->count());

            $this->tearDownRound();
        }
    }

    #[Test]
    public function an_admin_cancelling_the_delivery_while_the_kitchen_moves_the_order_never_deadlocks(): void
    {
        [$order, $offer, $driver] = $this->offeredOrder();
        $delivery = app(OfferAcceptance::class)->accept($offer, $driver);
        $admin = User::factory()->admin()->create();

        $cancel = $this->inChild(fn () => app(DeliveryStateMachine::class)->cancel($delivery, $admin, 'Restaurant closed'), 'deliveries');
        usleep(100_000);
        $advance = $this->inChild(fn () => app(DeliveryStateMachine::class)->advance($delivery, DeliveryStage::ToRestaurant, $driver), 'deliveries');

        $this->assertSame('ok', $this->outcomeOf($cancel));
        $this->assertContains($this->outcomeOf($advance), ['ok', 'domain:INVALID_STAGE_TRANSITION']);
        $this->assertSame(OrderStatus::Cancelled, $order->fresh()->status);
    }

    private function tearDownRound(): void
    {
        $this->allowAuditTruncation();
        DB::statement('truncate table users, restaurants, delivery_zones, roles, permissions restart identity cascade');
        $this->restoreAuditTruncationGuard();
        app()['cache']->forget('spatie.permission.cache');
    }
}
