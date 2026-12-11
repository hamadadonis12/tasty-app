<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Application\Customers\OrderPlacement;
use App\Application\Orders\OrderPayments;
use App\Application\Realtime\EventBus;
use App\Domain\Accounts\Role;
use App\Domain\Orders\OrderPaymentMethod;
use App\Domain\Orders\OrderStatus;
use App\Jobs\SendPushNotification;
use App\Models\Branch;
use App\Models\BranchHour;
use App\Models\Customer;
use App\Models\CustomerAddress;
use App\Models\MenuCategory;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * QA TL-055: the customer is told when their order is placed.
 */
final class OrderPlacedPushTest extends TestCase
{
    use RefreshDatabase;

    private const HOME = [-4.3167, 15.3000];

    private Branch $branch;

    private MenuItem $burger;

    private Customer $customer;

    private CustomerAddress $address;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-11 09:00:00', 'UTC'));
        Queue::fake();

        $restaurant = Restaurant::factory()->create(['name' => 'Burger Lab']);
        $this->branch = Branch::factory()->create(['restaurant_id' => $restaurant->id]);
        foreach (range(0, 6) as $weekday) {
            BranchHour::factory()->on($weekday, '08:00:00', '22:00:00')->create(['branch_id' => $this->branch->id]);
        }

        $category = MenuCategory::factory()->create(['restaurant_id' => $restaurant->id]);
        $this->burger = MenuItem::factory()->create(['menu_category_id' => $category->id, 'price_centimes' => 850000]);

        $login = User::factory()->withRole(Role::Customer)->create();
        $this->customer = Customer::factory()->create(['phone' => '+243850000001', 'user_id' => $login->id]);
        $this->address = CustomerAddress::factory()->at(...self::HOME)->create(['customer_id' => $this->customer->id]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function place(OrderPaymentMethod $method = OrderPaymentMethod::Cash): Order
    {
        return app(OrderPlacement::class)->place(
            $this->customer,
            $this->branch,
            $this->address,
            [['item_id' => $this->burger->public_id, 'quantity' => 1]],
            (string) Str::uuid(),
            paymentMethod: $method,
        );
    }

    /** @return list<SendPushNotification> the pushes queued for the customer */
    private function pushes(): array
    {
        return Queue::pushed(SendPushNotification::class)
            ->filter(fn (SendPushNotification $job): bool => $job->userId === (int) $this->customer->user_id)
            ->values()->all();
    }

    #[Test]
    public function placing_an_order_tells_the_customer_the_restaurant_has_it(): void
    {
        $order = $this->place();

        $pushes = $this->pushes();
        $this->assertCount(1, $pushes);
        $this->assertSame('customer', $pushes[0]->app);
        $this->assertSame('Order placed', $pushes[0]->title);
        $this->assertSame(':restaurant has your order.', $pushes[0]->body);
        $this->assertSame('Burger Lab', $pushes[0]->replace['restaurant']);
        // A tap opens the order; the lock-screen card follows the status.
        $this->assertSame(['type' => 'order.changed', 'order_id' => $order->public_id, 'status' => 'placed'], array_intersect_key($pushes[0]->data, array_flip(['type', 'order_id', 'status'])));

        // In the inbox too.
        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $this->customer->user_id)->where('title_key', 'Order placed')->count());

        // Worded in the phone's language when sent.
        $this->assertSame('Burger Lab a reçu votre commande.', __($pushes[0]->body, $pushes[0]->replace, 'fr'));
    }

    #[Test]
    public function an_unpaid_mobile_money_order_is_waiting_for_payment_until_it_is_paid(): void
    {
        $order = $this->place(OrderPaymentMethod::Mpesa);

        $pushes = $this->pushes();
        $this->assertCount(1, $pushes);
        $this->assertSame('Waiting for payment', $pushes[0]->title);
        $this->assertSame('Order :reference is waiting for your payment. :restaurant gets it once it is paid.', $pushes[0]->body);
        $this->assertSame($order->reference, $pushes[0]->replace['reference']);

        // The money lands: now the restaurant has it.
        app(OrderPayments::class)->paid($order);

        $pushes = $this->pushes();
        $this->assertCount(2, $pushes);
        $this->assertSame('Order placed', $pushes[1]->title);
    }

    #[Test]
    public function an_order_for_later_is_told_it_is_booked(): void
    {
        $order = Order::factory()->create([
            'customer_id' => $this->customer->id,
            'branch_id' => $this->branch->id,
            'status' => OrderStatus::Scheduled,
            'scheduled_for' => now()->addHours(3),
        ]);

        // What placement announces for an order for later.
        app(EventBus::class)->orderChanged($order, null, OrderStatus::Scheduled->value);

        $this->assertSame('Order scheduled', $this->pushes()[0]->title);
        $this->assertSame('Commande programmée', __($this->pushes()[0]->title, [], 'fr'));
    }

    #[Test]
    public function a_customer_who_turned_order_updates_off_gets_no_push_but_keeps_it_in_the_inbox(): void
    {
        $this->customer->forceFill(['notify_order_updates' => false])->save();

        $this->place();

        $this->assertSame([], $this->pushes());
        $this->assertSame(1, DB::table('user_notifications')->where('user_id', $this->customer->user_id)->where('title_key', 'Order placed')->count());
    }
}
