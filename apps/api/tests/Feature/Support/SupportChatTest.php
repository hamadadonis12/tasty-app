<?php

declare(strict_types=1);

namespace Tests\Feature\Support;

use App\Application\Support\SupportCases;
use App\Domain\Accounts\Role;
use App\Domain\Payments\PaymentStatus;
use App\Domain\Providers\PushGateway;
use App\Domain\Providers\PushSender;
use App\Jobs\RefundPayment;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\DeviceToken;
use App\Models\Order;
use App\Models\Payment;
use App\Models\RealtimeEvent;
use App\Models\SupportCannedReply;
use App\Models\SupportChat;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Live support chat with customers, and giving a payment back within limits
 * (close-out: live support chat).
 */
final class SupportChatTest extends TestCase
{
    use RefreshDatabase;

    private User $agent;

    private User $customerUser;

    private Customer $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-12 10:00:00', 'UTC'));
        $this->agent = User::factory()->admin()->create(['name' => 'Grace Agent']);
        $this->customerUser = User::factory()->withRole(Role::Customer)->create(['name' => 'Amani Kabeya']);
        $this->customer = Customer::factory()->create(['user_id' => $this->customerUser->id, 'name' => 'Amani Kabeya']);

        $this->app->instance(PushGateway::class, new class implements PushGateway
        {
            public function publish(string $key, array $notification): void {}

            public function name(): string
            {
                return 'capture';
            }
        });
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function write(string $body, array $extra = []): string
    {
        return (string) $this->actingAs($this->customerUser)
            ->postJson('/api/v1/customer/support/chat/messages', ['body' => $body] + $extra)
            ->assertCreated()->json('data.id');
    }

    #[Test]
    public function one_inbox_holds_customer_chats_and_driver_cases(): void
    {
        $order = Order::factory()->create(['customer_id' => $this->customer->id]);
        $chat = $this->write('Where is my food?', ['order_id' => $order->public_id, 'topic' => 'order_late']);
        $driver = User::factory()->create(['name' => 'David Kasongo']);
        $case = app(SupportCases::class)->open('driver', 'customer_not_answering', 'high', $driver, 'Customer not answering at the door', 'operations', ['order' => $order]);

        $data = $this->actingAs($this->agent)->getJson('/api/v1/admin/support/inbox')->assertOk()->json('data');

        $this->assertSame(2, $data['counts']['open']);
        $this->assertSame(2, $data['counts']['waiting']);
        $byKind = collect($data['items'])->keyBy('kind');
        $this->assertSame($chat, $byKind['chat']['id']);
        $this->assertSame('Amani Kabeya', $byKind['chat']['name']);
        $this->assertSame($order->reference, $byKind['chat']['order']['reference']);
        $this->assertSame($case->public_id, $byKind['case']['id']);
        $this->assertSame('driver', $byKind['case']['party']);
        $this->assertSame('David Kasongo', $byKind['case']['name']);

        $this->actingAs($this->agent)->getJson('/api/v1/admin/support/inbox?view=mine')->assertOk()->assertJsonCount(0, 'data.items');
    }

    #[Test]
    public function support_writes_first_to_a_customer_and_a_second_start_joins_the_open_chat(): void
    {
        $first = $this->actingAs($this->agent)->postJson('/api/v1/admin/support/chats/start', ['customer_id' => $this->customer->public_id, 'body' => 'Hello, about your refund'])
            ->assertCreated()->json('data.id');
        $this->assertSame($first, $this->actingAs($this->agent)->postJson('/api/v1/admin/support/chats/start', ['customer_id' => $this->customer->public_id, 'body' => 'It is on your wallet'])
            ->assertCreated()->json('data.id'));
        $chat = SupportChat::query()->where('public_id', $first)->firstOrFail();
        $this->assertSame('active', $chat->getAttribute('status'));
        $this->assertSame((int) $this->agent->id, (int) $chat->getAttribute('assigned_to'));
        $this->assertSame(2, $chat->messages()->count());
    }

    #[Test]
    public function a_customer_chat_waits_in_the_queue_and_writing_again_adds_to_it(): void
    {
        $order = Order::factory()->create(['customer_id' => $this->customer->id]);
        $id = $this->write('Where is my food?', ['order_id' => $order->public_id, 'topic' => 'order_late']);
        $this->assertSame($id, $this->write('Still waiting.'));

        $this->actingAs($this->agent)->getJson('/api/v1/admin/support/chats')
            ->assertOk()
            ->assertJsonPath('meta.waiting', 1)
            ->assertJsonPath('data.0.id', $id)
            ->assertJsonPath('data.0.status', 'waiting')
            ->assertJsonPath('data.0.customer_name', 'Amani Kabeya')
            ->assertJsonPath('data.0.order.reference', $order->reference)
            ->assertJsonPath('data.0.last_message.body', 'Still waiting.');

        $this->actingAs($this->agent)->getJson("/api/v1/admin/support/chats/{$id}")
            ->assertOk()
            ->assertJsonCount(2, 'data.messages')
            ->assertJsonPath('data.customer.orders.0.reference', $order->reference);
    }

    #[Test]
    public function the_first_answer_timer_is_shown_and_missing_it_stays_visible(): void
    {
        $id = $this->write('Hello?');
        Carbon::setTestNow(now()->addMinutes(5));

        $this->actingAs($this->agent)->getJson("/api/v1/admin/support/chats/{$id}")
            ->assertJsonPath('data.timers.first_response_missed', true)
            ->assertJsonPath('data.timers.reply_overdue', true);

        $this->actingAs($this->agent)->postJson("/api/v1/admin/support/chats/{$id}/messages", ['body' => 'Sorry, here now.'])
            ->assertOk()
            ->assertJsonPath('data.status', 'active')
            ->assertJsonPath('data.assigned_to_me', true)
            ->assertJsonPath('data.timers.waiting_since', null)
            // Answered late: still shown as missed.
            ->assertJsonPath('data.timers.first_response_missed', true);
    }

    #[Test]
    public function an_agent_takes_answers_with_a_ready_answer_and_closes_with_an_outcome(): void
    {
        $id = $this->write('My order was wrong');
        $canned = SupportCannedReply::factory()->create();

        $this->actingAs($this->agent)->postJson("/api/v1/admin/support/chats/{$id}/assign")
            ->assertOk()->assertJsonPath('data.assigned_to.name', 'Grace Agent');
        $this->actingAs($this->agent)->postJson("/api/v1/admin/support/chats/{$id}/messages", [
            'body' => 'Désolé pour l’attente.', 'canned_reply_id' => $canned->public_id,
        ])->assertOk();

        // The customer's app hears it on their own channel.
        $this->assertTrue(RealtimeEvent::where('type', 'support_chat.changed')->where('audience_type', 'user')->where('audience_id', $this->customerUser->id)->exists());

        $this->actingAs($this->agent)->postJson("/api/v1/admin/support/chats/{$id}/close", ['outcome' => 'resolved', 'note' => 'Explained'])
            ->assertOk()->assertJsonPath('data.status', 'closed')->assertJsonPath('data.outcome', 'resolved');
        $this->assertTrue(AuditLog::where('action', 'support_chat.closed')->exists());

        // The customer reads how it ended; writing again opens a new chat.
        $this->actingAs($this->customerUser)->getJson('/api/v1/customer/support/chat')
            ->assertOk()->assertJsonPath('data.status', 'closed')->assertJsonPath('data.messages.2.author', 'agent');
        $this->assertNotSame($id, $this->write('One more thing'));
        $this->actingAs($this->agent)->postJson("/api/v1/admin/support/chats/{$id}/messages", ['body' => 'Late'])->assertStatus(422);
    }

    #[Test]
    public function a_customer_cannot_attach_someone_elses_order_and_others_cannot_see_the_queue(): void
    {
        $other = Order::factory()->create();
        $this->actingAs($this->customerUser)
            ->postJson('/api/v1/customer/support/chat/messages', ['body' => 'Hi', 'order_id' => $other->public_id])
            ->assertNotFound();

        $this->actingAs($this->customerUser)->getJson('/api/v1/admin/support/chats')->assertForbidden();
        $this->assertSame(0, SupportChat::count());
    }

    #[Test]
    public function a_refund_within_the_limit_is_requested_and_above_it_needs_finance(): void
    {
        Queue::fake();
        config(['support.chat.refund_limit_minor' => ['CDF' => 1_000_000, 'USD' => 1_000]]);
        $small = Order::factory()->create(['customer_id' => $this->customer->id]);
        $paid = Payment::factory()->create(['order_id' => $small->id, 'status' => PaymentStatus::Succeeded, 'amount_centimes' => 500_000, 'succeeded_at' => now()]);
        $big = Order::factory()->create(['customer_id' => $this->customer->id]);
        Payment::factory()->create(['order_id' => $big->id, 'status' => PaymentStatus::Succeeded, 'amount_centimes' => 5_000_000, 'succeeded_at' => now()]);

        $limited = User::factory()->create();
        $limited->givePermissionTo('admin.support.refund');

        $this->actingAs($limited)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/orders/{$small->public_id}/support-refund", ['reason' => 'Order arrived cold'])
            ->assertCreated()->assertJsonPath('data.amount_minor', 500_000);
        $this->assertNotNull($paid->fresh()?->refund_required_at);
        Queue::assertPushed(RefundPayment::class);

        // Asked again: nothing is paid twice.
        $this->actingAs($limited)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/orders/{$small->public_id}/support-refund", ['reason' => 'Order arrived cold'])
            ->assertStatus(422);

        $this->actingAs($limited)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/orders/{$big->public_id}/support-refund", ['reason' => 'Wrong order entirely'])
            ->assertStatus(422);
        $this->assertTrue(AuditLog::where('action', 'order.support_refund_refused')->exists());

        // The full administrator has the finance permission too.
        $this->actingAs($this->agent)->withHeader('Idempotency-Key', (string) Str::uuid())
            ->postJson("/api/v1/admin/orders/{$big->public_id}/support-refund", ['reason' => 'Wrong order entirely'])
            ->assertCreated();
    }

    #[Test]
    public function the_console_is_told_whether_a_reply_reaches_the_customer_s_phone(): void
    {
        // Staging report S19: "The customer gets a notification" was shown
        // while no phone could receive one.
        $id = $this->write('Hello?');

        $this->actingAs($this->agent)->postJson("/api/v1/admin/support/chats/{$id}/messages", ['body' => 'Here.'])
            ->assertOk()->assertJsonPath('data.customer_gets_push', false);

        $this->app->instance(PushSender::class, new class implements PushSender
        {
            public function send(string $token, string $title, string $body, array $data = []): array
            {
                return ['delivered' => true, 'simulated' => false, 'unregistered' => false, 'provider' => 'test', 'reference' => null];
            }

            public function isConfigured(): bool
            {
                return true;
            }

            public function name(): string
            {
                return 'test';
            }
        });
        DeviceToken::query()->create([
            'user_id' => $this->customerUser->id, 'app' => 'customer', 'platform' => 'android',
            'token' => 'token-1', 'last_seen_at' => now(),
        ]);

        $this->actingAs($this->agent)->getJson("/api/v1/admin/support/chats/{$id}")
            ->assertOk()->assertJsonPath('data.customer_gets_push', true);
    }
}
