<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Application\Notifications\PushNotifier;
use App\Domain\Accounts\Role;
use App\Domain\Orders\OrderStatus;
use App\Jobs\SendPushNotification;
use App\Models\Customer;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staging report Q6: the inbox showed placed, accepted, preparing and
 * cancelled, but not "ready for its driver".
 */
final class ReadyInInboxTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_delivery_order_ready_for_its_driver_is_kept_in_the_inbox_without_waking_the_phone(): void
    {
        $this->seedRoles();
        Queue::fake();
        $login = User::factory()->withRole(Role::Customer)->create();
        $customer = Customer::factory()->create(['user_id' => $login->id]);
        $order = Order::factory()->ready()->create(['customer_id' => $customer->id]);

        app(PushNotifier::class)->orderChanged($order, OrderStatus::Ready->value);

        $row = DB::table('user_notifications')->where('user_id', $login->id)->sole();
        $this->assertSame('Ready for its driver', $row->title_key);
        $this->assertSame('ready', json_decode((string) $row->data, true)['status']);
        Queue::assertNotPushed(SendPushNotification::class);
    }
}
