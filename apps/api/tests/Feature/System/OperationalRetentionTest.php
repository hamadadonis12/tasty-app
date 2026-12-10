<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use App\Application\Drivers\LocationPartitions;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\DispatchAttempt;
use App\Models\DispatchAttemptRejection;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\HandoverAttempt;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Offers, dispatch runs and handover attempts no longer grow forever
 * (audit NF-058).
 */
final class OperationalRetentionTest extends TestCase
{
    use RefreshDatabase;

    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->driver = Driver::factory()->create();
    }

    #[Test]
    public function old_records_of_finished_deliveries_are_pruned(): void
    {
        $old = now()->subDays(100);
        $finished = $this->delivery('delivered');
        $recent = $this->delivery('cancelled');

        $this->offer($finished, 'declined', $old);
        $kept = $this->offer($recent, 'expired', now()->subDays(10));
        $attempt = $this->makeAttempt($finished, $old);
        DispatchAttemptRejection::create(['dispatch_attempt_id' => $attempt->id, 'driver_id' => $this->driver->id, 'reason' => 'too_far']);
        $keptAttempt = $this->makeAttempt($recent, now()->subDays(10));
        $this->handover($finished, $old);
        $keptHandover = $this->handover($recent, now()->subDays(10));

        Artisan::call('model:prune', ['--model' => [DispatchOffer::class, DispatchAttempt::class, HandoverAttempt::class]]);

        $this->assertSame([$kept->id], DispatchOffer::pluck('id')->all());
        $this->assertSame([$keptAttempt->id], DispatchAttempt::pluck('id')->all());
        $this->assertSame(0, DispatchAttemptRejection::count(), 'Rejections go with their attempt.');
        $this->assertSame([$keptHandover->id], HandoverAttempt::pluck('id')->all());
    }

    #[Test]
    public function nothing_about_a_delivery_still_under_way_is_removed(): void
    {
        $old = now()->subDays(200);
        $live = $this->delivery('toCustomer');

        $this->offer($live, 'declined', $old);
        $this->makeAttempt($live, $old);
        $this->handover($live, $old);

        Artisan::call('model:prune', ['--model' => [DispatchOffer::class, DispatchAttempt::class, HandoverAttempt::class]]);

        $this->assertSame(1, DispatchOffer::count());
        $this->assertSame(1, DispatchAttempt::count());
        $this->assertSame(1, HandoverAttempt::count());
    }

    #[Test]
    public function the_retention_periods_come_from_configuration(): void
    {
        config(['retention.dispatch_offers_days' => 5]);
        $finished = $this->delivery('delivered');
        $this->offer($finished, 'expired', now()->subDays(6));

        Artisan::call('model:prune', ['--model' => [DispatchOffer::class]]);

        $this->assertSame(0, DispatchOffer::count());
    }

    #[Test]
    public function a_far_future_fix_in_the_catch_all_partition_does_not_stay_forever(): void
    {
        DB::table('driver_location_history')->insert([
            'driver_id' => $this->driver->id, 'lat' => -4.3, 'lng' => 15.3, 'h3_cell' => '886a0c8c7ffffff',
            'recorded_at' => '2199-01-01 00:00:00+00', 'created_at' => now()->subDays(40),
        ]);

        $purged = app(LocationPartitions::class)->maintain()['purged'];

        $this->assertSame(1, $purged);
        $this->assertSame(0, DB::table('driver_location_history_default')->count());
    }

    private function delivery(string $stage): Delivery
    {
        $order = Order::factory()->create(['branch_id' => Branch::factory()->create()->id]);

        return Delivery::create([
            'order_id' => $order->id,
            'driver_id' => in_array($stage, ['toCustomer', 'delivered'], true) ? $this->driver->id : null,
            'stage' => $stage,
            'branch_h3' => '886a0c8c7ffffff',
            'customer_h3' => '886a0c8c7ffffff',
            'payout_centimes' => 250000,
        ]);
    }

    private function offer(Delivery $delivery, string $status, \DateTimeInterface $at): DispatchOffer
    {
        return DispatchOffer::factory()->create([
            'delivery_id' => $delivery->id,
            'driver_id' => $this->driver->id,
            'status' => $status,
            'score' => 1.0,
            'offered_at' => $at,
            'expires_at' => $at,
            'responded_at' => $at,
        ]);
    }

    private function makeAttempt(Delivery $delivery, \DateTimeInterface $at): DispatchAttempt
    {
        return DispatchAttempt::create([
            'delivery_id' => $delivery->id, 'ring_reached' => 1, 'candidates_found' => 0,
            'outcome' => 'no_candidates', 'occurred_at' => $at,
        ]);
    }

    private function handover(Delivery $delivery, \DateTimeInterface $at): HandoverAttempt
    {
        return HandoverAttempt::create([
            'delivery_id' => $delivery->id, 'driver_id' => $this->driver->id, 'result' => 'wrong_code',
            'ip_address' => '203.0.113.7', 'attempted_at' => $at,
        ]);
    }
}
