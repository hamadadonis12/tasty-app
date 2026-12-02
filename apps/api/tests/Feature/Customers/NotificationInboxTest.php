<?php

declare(strict_types=1);

namespace Tests\Feature\Customers;

use App\Application\Customers\CustomerAuthService;
use App\Application\Notifications\PushNotifier;
use App\Jobs\SendPushNotification;
use App\Models\Customer;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The notifications inbox and its settings (audit G-112).
 */
final class NotificationInboxTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        config(['otp.expose_in_responses' => true, 'features.flags.push-notifications.rollout_percent' => 100]);
        Queue::fake();

        $auth = app(CustomerAuthService::class);
        $begin = $auth->beginSignup(['first_name' => 'A', 'last_name' => 'B', 'email' => 'a@example.test', 'phone' => '+243850000021']);
        $result = $auth->verifySignup('+243850000021', $begin['code'], 'test', $begin['registration_id']);
        $this->token = $result['token'];
        $this->customer = $result['customer'];
    }

    #[Test]
    public function an_order_update_lands_in_the_inbox_and_can_be_marked_read(): void
    {
        $order = Order::factory()->create(['customer_id' => $this->customer->id]);
        app(PushNotifier::class)->orderChanged($order, 'accepted');

        $inbox = $this->withToken($this->token)->getJson('/api/v1/customer/notifications')->assertOk();
        $this->assertCount(1, $inbox->json('data'));
        $this->assertStringContainsString($order->reference, $inbox->json('data.0.body'));
        $this->assertFalse($inbox->json('data.0.read'));

        $this->withToken($this->token)->postJson('/api/v1/customer/notifications/read-all')->assertNoContent();
        $this->withToken($this->token)->getJson('/api/v1/customer/notifications')->assertJsonPath('data.0.read', true);
    }

    #[Test]
    public function turning_order_updates_off_stops_the_push_but_keeps_the_inbox(): void
    {
        $this->withToken($this->token)->patchJson('/api/v1/customer/notification-settings', ['order_updates' => false])
            ->assertOk()->assertJsonPath('data.order_updates', false);

        $order = Order::factory()->create(['customer_id' => $this->customer->id]);
        app(PushNotifier::class)->orderChanged($order->fresh(), 'accepted');

        Queue::assertNotPushed(SendPushNotification::class);
        $this->withToken($this->token)->getJson('/api/v1/customer/notifications')->assertJsonCount(1, 'data');
    }
}
