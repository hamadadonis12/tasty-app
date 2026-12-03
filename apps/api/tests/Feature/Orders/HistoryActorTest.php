<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\OfferAcceptance;
use App\Application\Orders\OrderStateMachine;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\DeliveryEvent;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Order and delivery history name the acting login with a real link, whoever
 * acted (audit NF-056).
 */
final class HistoryActorTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    #[Test]
    public function every_history_row_names_a_login(): void
    {
        $order = Order::factory()->ready()->create(['branch_id' => Branch::factory()->create()->id]);
        $driver = Driver::factory()->readyInGombe()->create();
        $delivery = app(DispatchService::class)->dispatch($order);
        $delivery = app(OfferAcceptance::class)->accept($delivery->offers()->sole(), $driver);
        app(DeliveryStateMachine::class)->advance($delivery, DeliveryStage::ToRestaurant, $driver);

        $byDriver = DeliveryEvent::query()->where('actor_type', 'driver')->get();
        $this->assertCount(2, $byDriver);
        foreach ($byDriver as $event) {
            $this->assertSame($driver->user_id, $event->getAttribute('actor_user_id'));
        }

        $admin = User::factory()->admin()->create();
        app(OrderStateMachine::class)->transition($order->fresh(), OrderStatus::Cancelled, $admin, 'Closed');
        $this->assertSame($admin->id, OrderEvent::query()->where('to_status', 'cancelled')->sole()->getAttribute('actor_user_id'));
    }

    #[Test]
    public function older_rows_are_filled_in_from_whoever_acted(): void
    {
        $customer = Customer::factory()->create();
        $driver = Driver::factory()->create();
        $staff = User::factory()->create();
        $branch = Branch::factory()->create();
        $order = Order::factory()->create(['branch_id' => $branch->id, 'customer_id' => $customer->id]);
        $deliveryId = DB::table('deliveries')->insertGetId([
            'public_id' => (string) Str::uuid(), 'order_id' => $order->id, 'stage' => 'cancelled',
            'branch_h3' => $branch->h3_cell, 'customer_h3' => $branch->h3_cell,
            'payout_centimes' => 0, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $old = fn (string $table, array $row) => DB::table($table)->insertGetId($row + ['occurred_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
        $byCustomer = $old('order_events', ['order_id' => $order->id, 'to_status' => 'placed', 'actor_type' => 'customer', 'actor_id' => $customer->id]);
        $byStaff = $old('order_events', ['order_id' => $order->id, 'from_status' => 'placed', 'to_status' => 'accepted', 'actor_type' => 'user', 'actor_id' => $staff->id]);
        $bySystem = $old('order_events', ['order_id' => $order->id, 'from_status' => 'accepted', 'to_status' => 'cancelled', 'actor_type' => 'system', 'actor_id' => null]);
        $byDriver = $old('delivery_events', ['delivery_id' => $deliveryId, 'from_stage' => 'offerPending', 'to_stage' => 'assigned', 'actor_type' => 'driver', 'actor_id' => $driver->id]);

        (require database_path('migrations/2026_12_04_110000_history_rows_name_the_acting_login.php'))->backfill();

        $this->assertSame($customer->user_id, DB::table('order_events')->where('id', $byCustomer)->value('actor_user_id'));
        $this->assertSame($staff->id, DB::table('order_events')->where('id', $byStaff)->value('actor_user_id'));
        $this->assertNull(DB::table('order_events')->where('id', $bySystem)->value('actor_user_id'));
        $this->assertSame($driver->user_id, DB::table('delivery_events')->where('id', $byDriver)->value('actor_user_id'));
    }

    #[Test]
    public function the_link_is_checked_by_the_database(): void
    {
        $order = Order::factory()->create(['branch_id' => Branch::factory()->create()->id]);

        $this->expectException(QueryException::class);
        OrderEvent::create(['order_id' => $order->id, 'to_status' => 'placed', 'actor_type' => 'user', 'actor_user_id' => 999999, 'occurred_at' => now()]);
    }
}
