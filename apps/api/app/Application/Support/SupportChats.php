<?php

declare(strict_types=1);

namespace App\Application\Support;

use App\Application\Audit\AuditLogger;
use App\Application\Realtime\EventBus;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\SupportCannedReply;
use App\Models\SupportChat;
use App\Models\SupportChatMessage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Live support chat with customers (close-out).
 *
 * A customer writes from the app; the chat waits in support's queue until an
 * agent takes it (or is given it); the agent answers, with a ready answer or
 * their own words, and closes it with an outcome. A customer has one open
 * chat at a time: writing again adds to it.
 *
 * Timers: the first answer is due a few minutes after the chat opens
 * (support.chat.first_response_minutes); after that each customer message
 * should be answered within support.chat.reply_minutes. They are shown on the
 * queue; missing one is shown, never hidden.
 *
 * Both sides hear about changes at once: the customer through their own
 * realtime channel and a push when support answers; support's console
 * through the support channel (the chat's id only).
 */
final class SupportChats
{
    public const OUTCOMES = ['resolved', 'credit_given', 'refund_given', 'escalated', 'no_reply', 'duplicate'];

    public const TOPICS = ['order_late', 'order_wrong', 'payment', 'account', 'other'];

    private const MAX_BODY = 2000;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly EventBus $events,
    ) {}

    /** The customer's open chat, if they have one. */
    public function openFor(int $userId): ?SupportChat
    {
        return SupportChat::query()->where('user_id', $userId)->where('status', '!=', 'closed')->first();
    }

    /**
     * The customer writes. Opens a chat when they have none open, otherwise
     * adds to it.
     */
    public function customerWrites(User $customer, string $body, ?int $orderId = null, ?string $topic = null, string $language = 'fr'): SupportChat
    {
        $body = $this->clean($body);

        try {
            $chat = DB::transaction(function () use ($customer, $body, $orderId, $topic, $language): SupportChat {
                $now = now();
                $chat = SupportChat::query()->where('user_id', $customer->id)->where('status', '!=', 'closed')->lockForUpdate()->first()
                    ?? SupportChat::create([
                        'user_id' => $customer->id,
                        'order_id' => $orderId,
                        'topic' => $topic,
                        'language' => in_array($language, ['en', 'fr'], true) ? $language : 'fr',
                        'status' => 'waiting',
                        'first_response_due_at' => $now->copy()->addMinutes((int) config('support.chat.first_response_minutes', 3)),
                    ]);

                // An order named later is kept when the chat had none.
                if ($orderId !== null && $chat->getAttribute('order_id') === null) {
                    $chat->setAttribute('order_id', $orderId);
                }

                $this->line($chat, 'customer', $customer->id, $body);
                $chat->forceFill([
                    'last_customer_message_at' => $now,
                    'customer_waiting_since' => $chat->getAttribute('customer_waiting_since') ?? $now,
                ])->save();

                return $chat;
            });
        } catch (QueryException $e) {
            // Two first messages at the same instant: the second joins the first's chat.
            if (($e->errorInfo[0] ?? null) === '23505') {
                return $this->customerWrites($customer, $body, $orderId, $topic, $language);
            }

            throw $e;
        }

        $this->changed($chat, toCustomer: false);

        return $chat;
    }

    /** An agent takes a chat from the queue, or gives it to a colleague. */
    public function assign(SupportChat $chat, User $assignee, User $actor): SupportChat
    {
        if (! $assignee->hasPermissionTo(Permission::AdminSupportManage->value)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['assignee_id' => [__('That person does not handle support.')]]);
        }

        $chat = DB::transaction(function () use ($chat, $assignee, $actor): SupportChat {
            $chat = SupportChat::query()->whereKey($chat->getKey())->lockForUpdate()->firstOrFail();
            $this->refuseIfClosed($chat);
            $before = $chat->getAttribute('assigned_to');

            $chat->forceFill(['assigned_to' => $assignee->id, 'assigned_at' => now(), 'status' => 'active'])->save();
            $this->line($chat, 'system', $actor->id, (int) $assignee->id === (int) $actor->id ? 'taken' : 'assigned');
            $this->audit->record('support_chat.assigned', $chat, $actor, null, ['assigned_to' => $before], ['assigned_to' => $assignee->id]);

            return $chat;
        });

        $this->changed($chat, toCustomer: false);

        return $chat;
    }

    /** Support answers. Taking the chat first if nobody has it. */
    /**
     * Support writes first to a customer (customers page, portal redesign:
     * "Chat"): their open chat if they have one, otherwise a new one already
     * with this agent. The customer is told by push, as for any reply.
     */
    public function agentStarts(User $customer, User $agent, string $body, ?int $orderId = null): SupportChat
    {
        $chat = DB::transaction(function () use ($customer, $agent, $orderId): SupportChat {
            $open = SupportChat::query()->where('user_id', $customer->id)->where('status', '!=', 'closed')->lockForUpdate()->first();

            return $open ?? SupportChat::create([
                'user_id' => $customer->id,
                'order_id' => $orderId,
                'language' => 'fr',
                'status' => 'active',
                'assigned_to' => $agent->id,
                'assigned_at' => now(),
                'first_response_due_at' => now(),
            ]);
        });
        $this->agentReplies($chat, $agent, $body);

        return $chat->fresh() ?? $chat;
    }

    public function agentReplies(SupportChat $chat, User $agent, string $body, ?SupportCannedReply $canned = null): SupportChatMessage
    {
        $body = $this->clean($body);

        [$chat, $message] = DB::transaction(function () use ($chat, $agent, $body, $canned): array {
            $chat = SupportChat::query()->whereKey($chat->getKey())->lockForUpdate()->firstOrFail();
            $this->refuseIfClosed($chat);
            $now = now();

            $message = $this->line($chat, 'agent', $agent->id, $body, $canned?->getKey());
            $chat->forceFill([
                'status' => 'active',
                'assigned_to' => $chat->getAttribute('assigned_to') ?? $agent->id,
                'assigned_at' => $chat->getAttribute('assigned_at') ?? $now,
                'first_responded_at' => $chat->getAttribute('first_responded_at') ?? $now,
                'last_agent_message_at' => $now,
                'customer_waiting_since' => null,
            ])->save();

            return [$chat, $message];
        });

        $this->changed($chat, toCustomer: true);
        $this->events->notify((int) $chat->getAttribute('user_id'), 'customer', [
            EventBus::translatable('Support replied'),
            EventBus::translatable(':message'),
        ], ['message' => Str::limit($body, 140)], [
            'type' => 'support_chat',
            'chat_id' => (string) $chat->public_id,
        ], inbox: false);

        return $message;
    }

    /** Closed with an outcome. The customer is told in the chat and by push. */
    public function close(SupportChat $chat, User $agent, string $outcome, ?string $note): SupportChat
    {
        if (! in_array($outcome, self::OUTCOMES, true)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['outcome' => [__('Choose how the chat ended.')]]);
        }

        $chat = DB::transaction(function () use ($chat, $agent, $outcome, $note): SupportChat {
            $chat = SupportChat::query()->whereKey($chat->getKey())->lockForUpdate()->firstOrFail();
            $this->refuseIfClosed($chat);

            $chat->forceFill([
                'status' => 'closed',
                'closed_at' => now(),
                'closed_by' => $agent->id,
                'outcome' => $outcome,
                'outcome_note' => $note === null || trim($note) === '' ? null : Str::limit(trim($note), 500, ''),
                'customer_waiting_since' => null,
            ])->save();
            $this->line($chat, 'system', $agent->id, 'closed:'.$outcome);
            $this->audit->record('support_chat.closed', $chat, $agent, $note, null, ['outcome' => $outcome]);

            return $chat;
        });

        $this->changed($chat, toCustomer: true);
        $this->events->notify((int) $chat->getAttribute('user_id'), 'customer', [
            EventBus::translatable('Your chat with support is closed'),
            EventBus::translatable('Write again at any time if you need us.'),
        ], [], ['type' => 'support_chat', 'chat_id' => (string) $chat->public_id], inbox: false);

        return $chat;
    }

    /**
     * The chat's timers, as the queue shows them.
     *
     * @return array{first_response_due_at: string, first_responded_at: ?string, first_response_missed: bool, waiting_since: ?string, reply_due_at: ?string, reply_overdue: bool, waiting_seconds: int}
     */
    public static function timers(SupportChat $chat, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $due = CarbonImmutable::instance($chat->first_response_due_at);
        $answered = $chat->first_responded_at === null ? null : CarbonImmutable::instance($chat->first_responded_at);
        $waiting = $chat->customer_waiting_since === null ? null : CarbonImmutable::instance($chat->customer_waiting_since);

        // Never answered: the first-answer time applies; then each new message gets the reply time.
        $replyDue = $waiting === null ? null : ($answered === null ? $due : $waiting->addMinutes((int) config('support.chat.reply_minutes', 5)));

        return [
            'first_response_due_at' => $due->toIso8601String(),
            'first_responded_at' => $answered?->toIso8601String(),
            'first_response_missed' => $answered === null ? ($now->greaterThan($due) && ! $chat->isClosed()) : $answered->greaterThan($due),
            'waiting_since' => $waiting?->toIso8601String(),
            'reply_due_at' => $replyDue?->toIso8601String(),
            'reply_overdue' => $replyDue !== null && $now->greaterThan($replyDue),
            'waiting_seconds' => $waiting === null ? 0 : (int) $waiting->diffInSeconds($now),
        ];
    }

    private function line(SupportChat $chat, string $author, ?int $userId, string $body, ?int $cannedId = null): SupportChatMessage
    {
        return SupportChatMessage::create([
            'support_chat_id' => $chat->getKey(),
            'author' => $author,
            'author_user_id' => $userId,
            'body' => $body,
            'support_canned_reply_id' => $cannedId,
            'created_at' => now(),
        ]);
    }

    private function clean(string $body): string
    {
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > self::MAX_BODY) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['body' => [__('Write a message of up to :max characters.', ['max' => self::MAX_BODY])]]);
        }

        return $body;
    }

    private function refuseIfClosed(SupportChat $chat): void
    {
        if ($chat->isClosed()) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['chat' => [__('This chat is closed.')]]);
        }
    }

    private function changed(SupportChat $chat, bool $toCustomer): void
    {
        $this->events->supportChatChanged((string) $chat->public_id);
        // The customer's app reads the chat again (durable, so a phone that
        // was offline catches up from the feed).
        $this->events->publish('support_chat.changed', ['chat_id' => (string) $chat->public_id, 'from_support' => $toCustomer], [['user', (int) $chat->getAttribute('user_id')]]);
    }
}
