<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\Delivery;
use App\Models\DeliveryEvent;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\LoyaltyEntry;
use App\Models\Order;
use App\Models\OrderEvent;
use App\Models\OrderItem;
use App\Models\Restaurant;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Deleting a parent row must not quietly destroy the record of what happened.
 *
 * Orders used to cascade from branches and customers, deliveries from orders,
 * and earnings from deliveries and drivers. So deleting one branch - a
 * closure, a correction, a tidy-up - erased every order it ever took, the
 * deliveries that carried them, the events proving what happened and the money
 * owed to the drivers who did the work. No error, no trace. These tests exist
 * because that is not the kind of bug anyone discovers in time.
 *
 * The rule is that the attempt fails loudly. A branch that is closing is
 * decommissioned through its status; an account that wants to leave should
 * have its personal details anonymised while the financial record stays.
 */
final class OrderRecordsSurviveDeletionTest extends TestCase
{
    use RefreshDatabase;

    private Restaurant $restaurant;

    private Branch $branch;

    private Customer $customer;

    private Order $order;

    private Delivery $delivery;

    private Driver $driver;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();

        $this->restaurant = Restaurant::factory()->create();
        $this->branch = Branch::factory()->create(['restaurant_id' => $this->restaurant->id]);
        $this->customer = Customer::factory()->create(['phone' => '+243850000031']);

        $address = CustomerAddress::factory()->create(['customer_id' => $this->customer->id]);

        $this->order = Order::factory()->create([
            'branch_id' => $this->branch->id,
            'customer_id' => $this->customer->id,
            'customer_address_id' => $address->id,
            'status' => 'delivered',
        ]);

        OrderItem::create([
            'order_id' => $this->order->id,
            'name' => 'Lab Classic',
            'unit_price_centimes' => 850000,
            'quantity' => 1,
            'line_total_centimes' => 850000,
        ]);

        OrderEvent::create([
            'order_id' => $this->order->id,
            'from_status' => null, 'to_status' => 'placed',
            'actor_type' => 'customer', 'occurred_at' => now(),
        ]);

        $this->driver = Driver::factory()->readyInGombe()->create();

        $this->delivery = Delivery::create([
            'order_id' => $this->order->id,
            'driver_id' => $this->driver->id,
            'stage' => 'delivered',
            'branch_h3' => $this->branch->h3_cell,
            'customer_h3' => $address->h3_cell,
            'payout_centimes' => 250000,
            'delivered_at' => now(),
        ]);

        DeliveryEvent::create([
            'delivery_id' => $this->delivery->id,
            'from_stage' => 'toCustomer', 'to_stage' => 'delivered',
            'actor_type' => 'driver', 'occurred_at' => now(),
        ]);

        DriverEarning::create([
            'driver_id' => $this->driver->id,
            'delivery_id' => $this->delivery->id,
            'amount_centimes' => 250000,
            'earned_at' => now(),
        ]);

        LoyaltyEntry::create([
            'customer_id' => $this->customer->id,
            'reason' => 'earned', 'points' => 14,
            'order_id' => $this->order->id, 'occurred_at' => now(),
        ]);
    }

    /**
     * Try the delete, and assert the whole record is still there afterwards.
     */
    private function assertCannotDelete(callable $delete, string $what): void
    {
        try {
            // Inside a savepoint: the refusal aborts the transaction it
            // happens in, and everything after it needs a usable connection to
            // check that the records are still there.
            DB::transaction($delete);
            $this->fail("Deleting the {$what} was allowed, and it takes the order history with it.");
        } catch (QueryException $e) {
            // 23503: foreign key violation. The database refused, which is the
            // point - an application-level guard could be bypassed by a
            // console command, a future endpoint or a hand-run query.
            $this->assertSame('23503', $e->errorInfo[0] ?? null, $e->getMessage());
        }

        $this->assertEverythingSurvived();
    }

    private function assertEverythingSurvived(): void
    {
        $this->assertSame(1, Order::whereKey($this->order->id)->count(), 'The order is gone.');
        $this->assertSame(1, OrderItem::where('order_id', $this->order->id)->count(), 'The order items are gone.');
        $this->assertSame(1, OrderEvent::where('order_id', $this->order->id)->count(), 'The order history is gone.');
        $this->assertSame(1, Delivery::whereKey($this->delivery->id)->count(), 'The delivery is gone.');
        $this->assertSame(
            1,
            DeliveryEvent::where('delivery_id', $this->delivery->id)->count(),
            'The delivery evidence is gone.',
        );
        $this->assertSame(
            1,
            DriverEarning::where('delivery_id', $this->delivery->id)->count(),
            "The driver's earning is gone.",
        );
    }

    #[Test]
    public function a_branch_cannot_be_deleted_out_from_under_its_orders(): void
    {
        // The database refuses a hard delete outright...
        $this->assertCannotDelete(fn () => $this->branch->forceDelete(), 'branch');
    }

    #[Test]
    public function a_restaurant_cannot_be_deleted_through_its_branches(): void
    {
        // branches still cascade from restaurants, so this is the indirect
        // route to the same damage - and it has to be blocked as well.
        $this->assertCannotDelete(fn () => $this->restaurant->forceDelete(), 'restaurant');
    }

    #[Test]
    public function an_ordinary_delete_hides_the_branch_and_keeps_its_history(): void
    {
        // ...and an ordinary delete is a soft one: the branch disappears from
        // browsing and lookups, while every order still knows where it came
        // from.
        $this->branch->delete();

        $this->assertSoftDeleted($this->branch);
        $this->assertNull(Branch::find($this->branch->id));

        $order = $this->order->fresh();
        $this->assertNotNull($order);
        $this->assertSame($this->branch->id, $order->branch->id);
    }

    #[Test]
    public function a_customer_cannot_be_deleted_out_from_under_their_orders(): void
    {
        $this->assertCannotDelete(fn () => $this->customer->delete(), 'customer');
    }

    #[Test]
    public function a_customer_with_only_a_points_ledger_still_cannot_be_deleted(): void
    {
        $other = Customer::factory()->create(['phone' => '+243850000032']);
        LoyaltyEntry::create([
            'customer_id' => $other->id, 'reason' => 'bonus',
            'points' => 500, 'occurred_at' => now(),
        ]);

        try {
            DB::transaction(fn () => $other->delete());
            $this->fail('A points ledger is a financial record and must not vanish with the account.');
        } catch (QueryException $e) {
            $this->assertSame('23503', $e->errorInfo[0] ?? null);
        }

        $this->assertSame(1, LoyaltyEntry::where('customer_id', $other->id)->count());
    }

    #[Test]
    public function a_driver_cannot_be_deleted_out_from_under_their_earnings(): void
    {
        $this->assertCannotDelete(fn () => $this->driver->delete(), 'driver');
    }

    #[Test]
    public function an_order_cannot_be_deleted_out_from_under_its_delivery(): void
    {
        $this->assertCannotDelete(fn () => $this->order->delete(), 'order');
    }

    #[Test]
    public function a_delivery_cannot_be_deleted_out_from_under_its_earning(): void
    {
        $this->assertCannotDelete(fn () => $this->delivery->delete(), 'delivery');
    }

    #[Test]
    public function a_branch_is_decommissioned_by_status_rather_than_deletion(): void
    {
        // The supported route, and the reason blocking deletion costs nothing:
        // a closed branch stops taking orders and keeps its history.
        $this->branch->forceFill(['status' => 'closed'])->save();

        $this->assertSame('closed', $this->branch->fresh()->status);
        $this->assertEverythingSurvived();
    }

    #[Test]
    public function deleting_a_saved_address_still_works_and_keeps_the_receipt(): void
    {
        // The one parent a customer controls directly. It must stay deletable,
        // which is why the order keeps its own snapshot of where it went.
        $this->order->address->delete();

        $order = $this->order->fresh();

        $this->assertNull($order->customer_address_id);
        $this->assertSame(1, Order::whereKey($this->order->id)->count());
        $this->assertSame(1, OrderItem::where('order_id', $this->order->id)->count());
    }
}
