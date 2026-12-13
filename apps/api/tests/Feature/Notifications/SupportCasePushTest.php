<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Jobs\SendPushNotification;
use App\Models\SupportCase;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Catalogue\Concerns\BuildsAShop;
use Tests\TestCase;

/**
 * The customer hears when support moves their case on (HungerStation plan
 * S3): a problem report changing status, or a message they sent being
 * acknowledged, answered or closed. Kept in the inbox always, pushed unless
 * they turned order updates off, as order pushes are; a tap opens My cases.
 */
final class SupportCasePushTest extends TestCase
{
    use BuildsAShop;
    use RefreshDatabase;

    private User $admin;

    private User $me;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Queue::fake();
        $this->buildShop();
        $this->admin = User::factory()->admin()->create();
        $this->me = $this->customerUser();
    }

    /** @return list<SendPushNotification> */
    private function casePushes(): array
    {
        return Queue::pushed(SendPushNotification::class)
            ->filter(fn (SendPushNotification $job): bool => ($job->data['type'] ?? null) === 'support.case_changed')
            ->values()->all();
    }

    /** @return list<array<string, mixed>> the customer's inbox rows about cases, oldest first */
    private function inbox(): array
    {
        return DB::table('user_notifications')->where('user_id', $this->me->id)->where('type', 'support.case_changed')
            ->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
    }

    private function report(): string
    {
        $order = $this->deliveredOrder();

        return (string) $this->actingAs($this->me)->postJson("/api/v1/customer/orders/{$order->public_id}/disputes", [
            'reason_code' => 'missing_items', 'description' => '1 × Fanta',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    }

    private function move(string $dispute, string $status, array $more = []): void
    {
        $this->actingAs($this->admin)->postJson("/api/v1/admin/disputes/{$dispute}/status", ['status' => $status] + $more,
            ['Idempotency-Key' => (string) Str::uuid()])->assertOk();
    }

    #[Test]
    public function each_move_of_a_problem_report_reaches_the_customer_and_opens_my_cases(): void
    {
        $dispute = $this->report();
        $reference = (string) SupportCase::where('source', 'dispute')->value('reference');
        // Opening it is the customer's own doing: nothing to tell them.
        $this->assertSame([], $this->casePushes());

        $this->move($dispute, 'investigating');
        $this->move($dispute, 'resolved', ['resolution_code' => 'no_action']);

        $pushes = $this->casePushes();
        $this->assertCount(2, $pushes);
        $this->assertSame((int) $this->me->id, $pushes[0]->userId);
        $this->assertSame('customer', $pushes[0]->app);
        $this->assertSame('We are looking into it', $pushes[0]->title);
        $this->assertSame('Our team is looking into your case :reference.', $pushes[0]->body);
        $this->assertSame(['reference' => $reference], $pushes[0]->replace);
        $this->assertSame([
            'type' => 'support.case_changed',
            'case_id' => $dispute,
            'case_kind' => 'dispute',
            'status' => 'investigating',
            'reference' => $reference,
        ], $pushes[0]->data);
        $this->assertSame('Case resolved', $pushes[1]->title);
        $this->assertSame('resolved', $pushes[1]->data['status']);
        $this->assertSame('Dossier résolu', __($pushes[1]->title, [], 'fr'));

        // The dispute's own support case closing with it tells nobody twice.
        $this->assertSame('resolved', SupportCase::where('source', 'dispute')->value('status'));
        $this->assertCount(2, $this->inbox());
        $this->assertSame($dispute, json_decode((string) $this->inbox()[1]['data'], true)['case_id']);
    }

    #[Test]
    public function with_order_updates_off_it_is_kept_in_the_inbox_but_not_pushed(): void
    {
        $this->customer->forceFill(['notify_order_updates' => false])->save();
        $dispute = $this->report();

        $this->move($dispute, 'rejected', ['note' => 'Delivered as ordered']);

        $this->assertSame([], $this->casePushes());
        $this->assertCount(1, $this->inbox());
        $this->assertSame('Case closed', $this->inbox()[0]['title_key']);

        // In the inbox, in the reader's language.
        $this->actingAs($this->me)->getJson('/api/v1/customer/notifications', ['Accept-Language' => 'fr'])->assertOk()
            ->assertJsonPath('data.0.type', 'support.case_changed')
            ->assertJsonPath('data.0.title', 'Dossier clos')
            ->assertJsonPath('data.0.data.case_id', $dispute);
    }

    #[Test]
    public function a_restaurants_dispute_tells_no_customer(): void
    {
        $order = $this->deliveredOrder();
        $dispute = (string) $this->actingAs($this->owner)->postJson("/api/v1/owner/orders/{$order->public_id}/disputes",
            ['reason_code' => 'commission_incorrect', 'description' => 'Charged 20% instead of 15%'], ['Idempotency-Key' => 'o-1'])->assertCreated()->json('data.id');

        $this->move($dispute, 'investigating');

        $this->assertSame([], $this->casePushes());
        $this->assertSame(0, DB::table('user_notifications')->where('type', 'support.case_changed')->count());
    }

    #[Test]
    public function a_message_to_support_is_followed_through_acknowledged_answered_and_closed(): void
    {
        $case = (string) $this->actingAs($this->me)->postJson('/api/v1/customer/support/cases', [
            'topic' => 'payment', 'message' => 'I was charged twice',
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');
        $act = fn (array $body) => $this->actingAs($this->admin)->postJson("/api/v1/admin/support/cases/{$case}/actions", $body)->assertOk();

        $act(['action' => 'acknowledge']);
        $act(['action' => 'note', 'note' => 'Check with finance']);
        $act(['action' => 'reply', 'note' => 'We refunded the second payment.']);
        $act(['action' => 'resolve', 'resolution_code' => 'fixed']);

        $pushes = $this->casePushes();
        // A staff note is not news for the customer.
        $this->assertSame(['status', 'reply', 'status'], array_map(fn (SendPushNotification $p): string => $p->title === 'Support replied' ? 'reply' : 'status', $pushes));
        $this->assertSame(['acknowledged', 'acknowledged', 'resolved'], array_map(fn (SendPushNotification $p): string => $p->data['status'], $pushes));
        $this->assertSame('request', $pushes[1]->data['case_kind']);
        $this->assertSame($case, $pushes[1]->data['case_id']);
        $this->assertSame('Support answered your request :reference.', $pushes[1]->body);
        $this->assertCount(3, $this->inbox());
    }
}
