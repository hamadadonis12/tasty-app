<?php

declare(strict_types=1);

namespace Tests\Feature\Catalogue;

use App\Models\Customer;
use App\Models\SupportCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * "Contact us" in the customer app: a customer writes to support, keeps the
 * reference, and reads support's answer in the app (TL-011).
 */
final class CustomerSupportRequestsTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-11 10:00:00', 'UTC'));
        $this->buildShop();
        $this->admin = User::factory()->admin()->create();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    #[Test]
    public function a_customer_writes_about_an_order_and_reads_the_reply(): void
    {
        $order = $this->deliveredOrder();
        $user = $this->customerUser();

        $created = $this->actingAs($user)->postJson('/api/v1/customer/support/cases', [
            'topic' => 'order_wrong', 'message' => 'The fries were missing.', 'order_id' => $order->public_id,
        ], ['Idempotency-Key' => 's-1'])->assertCreated()
            ->assertJsonPath('data.topic', 'order_wrong')
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.order.reference', $order->reference)
            ->assertJsonPath('data.messages.0.from', 'you')
            ->assertJsonPath('data.messages.0.body', 'The fries were missing.')
            // Staff-only details stay out.
            ->assertJsonMissingPath('data.priority')
            ->assertJsonMissingPath('data.team')
            ->json('data');

        $this->assertMatchesRegularExpression('/^SC-[A-Z0-9]{8}$/', $created['reference']);
        $case = SupportCase::where('public_id', $created['id'])->firstOrFail();
        $this->assertSame('customer-care', $case->team?->code);

        // A staff note is not shown; a reply is, and reaches the phone.
        $this->actingAs($this->admin)->postJson("/api/v1/admin/support/cases/{$case->public_id}/actions", ['action' => 'note', 'note' => 'Check with the kitchen'])->assertOk();
        $this->actingAs($this->admin)->postJson("/api/v1/admin/support/cases/{$case->public_id}/actions", ['action' => 'reply'])->assertStatus(422);
        $this->actingAs($this->admin)->postJson("/api/v1/admin/support/cases/{$case->public_id}/actions", [
            'action' => 'reply', 'note' => 'Sorry! We have refunded the fries.',
        ])->assertOk()->assertJsonPath('data.status', 'acknowledged');

        $this->actingAs($user)->getJson("/api/v1/customer/support/cases/{$case->public_id}")->assertOk()
            ->assertJsonCount(2, 'data.messages')
            ->assertJsonPath('data.messages.1.from', 'support')
            ->assertJsonPath('data.messages.1.body', 'Sorry! We have refunded the fries.')
            ->assertJsonPath('data.replies', 1);

        $this->assertDatabaseHas('user_notifications', ['user_id' => $user->id, 'type' => 'support.case_changed']);

        $this->actingAs($user)->getJson('/api/v1/customer/support/cases')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.reference', $created['reference'])
            ->assertJsonPath('data.0.replies', 1);
    }

    #[Test]
    public function a_customer_can_write_without_an_order_and_add_to_an_open_request(): void
    {
        $user = $this->customerUser();

        $id = $this->actingAs($user)->postJson('/api/v1/customer/support/cases', [
            'topic' => 'account', 'message' => 'I want to change my number.',
        ], ['Idempotency-Key' => 's-2'])->assertCreated()->assertJsonPath('data.order', null)->json('data.id');

        $this->actingAs($user)->postJson("/api/v1/customer/support/cases/{$id}/messages", ['message' => 'It is 089 000 0000.'],
            ['Idempotency-Key' => 's-3'])->assertOk()->assertJsonCount(2, 'data.messages')->assertJsonPath('data.messages.1.from', 'you');

        $case = SupportCase::where('public_id', $id)->firstOrFail();
        $this->actingAs($this->admin)->postJson("/api/v1/admin/support/cases/{$case->public_id}/actions", [
            'action' => 'resolve', 'resolution_code' => 'answered',
        ])->assertOk();

        // A closed request is not reopened by a new message.
        $this->actingAs($user)->postJson("/api/v1/customer/support/cases/{$id}/messages", ['message' => 'Hello?'],
            ['Idempotency-Key' => 's-4'])->assertStatus(422);
    }

    #[Test]
    public function the_request_must_say_something_and_name_an_order_of_theirs(): void
    {
        $user = $this->customerUser();
        $this->actingAs($user)->postJson('/api/v1/customer/support/cases', ['topic' => 'other', 'message' => ''],
            ['Idempotency-Key' => 's-5'])->assertStatus(422);
        $this->actingAs($user)->postJson('/api/v1/customer/support/cases', ['topic' => 'driver_stuck', 'message' => 'Help me please'],
            ['Idempotency-Key' => 's-6'])->assertStatus(422);

        $stranger = Customer::factory()->create();
        $theirs = $this->deliveredOrder([], null, $stranger);
        $this->actingAs($user)->postJson('/api/v1/customer/support/cases', [
            'topic' => 'order_wrong', 'message' => 'Not mine', 'order_id' => $theirs->public_id,
        ], ['Idempotency-Key' => 's-7'])->assertNotFound();

        $this->assertSame(0, SupportCase::count());
    }

    #[Test]
    public function nobody_reads_another_customers_requests(): void
    {
        $user = $this->customerUser();
        $id = $this->actingAs($user)->postJson('/api/v1/customer/support/cases', ['topic' => 'other', 'message' => 'Mine only'],
            ['Idempotency-Key' => 's-8'])->assertCreated()->json('data.id');

        $other = $this->customerUser(Customer::factory()->create());
        $this->actingAs($other)->getJson("/api/v1/customer/support/cases/{$id}")->assertNotFound();
        $this->actingAs($other)->getJson('/api/v1/customer/support/cases')->assertOk()->assertJsonCount(0, 'data');
        $this->actingAs($other)->postJson("/api/v1/customer/support/cases/{$id}/messages", ['message' => 'Hi'],
            ['Idempotency-Key' => 's-9'])->assertNotFound();

        $this->assertSame(0, DB::table('support_case_events')->where('action', 'customer_message')->count());
    }
}
