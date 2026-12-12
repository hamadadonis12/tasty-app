<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Application\Audit\AuditLogger;
use App\Application\Features\FeatureFlags;
use App\Application\Realtime\EventBus;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Delivery;
use App\Models\DeliveryChatMessage;
use App\Models\Driver;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Chat between an order's customer and its driver, beside the in-app calls
 * (package "After ordering", item 4; docs/ops/order-chat.md).
 *
 * The rules, all decided here and nowhere in the apps:
 * - only the order's customer and the driver carrying it; a driver the
 *   order was taken away from no longer sees it, and anyone else gets
 *   "not found";
 * - only while the delivery is under way, and up to 30 minutes after it was
 *   delivered or cancelled (chat.window_minutes_after);
 * - phone numbers and email addresses typed into a message are hidden
 *   before it is stored, so the chat can never be used to swap numbers;
 * - the text is encrypted at rest and deleted after 30 days (chat:prune);
 * - support may read an order's chat from the console, and each reading is
 *   on the audit trail.
 *
 * Delivery: each message is stored, then the other side is nudged on its
 * own private live-update channel ("chat.message", ids only) and sent a
 * push for when the app is closed. The apps read the messages from this
 * API, so a phone whose socket is down still gets them, by reading.
 */
final class DeliveryChat
{
    /** Ready-made messages each side can send with one tap. */
    public const QUICK_REPLIES = [
        'driver' => ['on_my_way', 'outside', 'cant_find_address', 'at_restaurant'],
        'customer' => ['leave_at_door', 'coming_down', 'wait_please', 'outside'],
    ];

    /** The stages during which the driver is working the delivery. */
    private const WORKING = [
        DeliveryStage::Assigned, DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant,
        DeliveryStage::PickedUp, DeliveryStage::ToCustomer, DeliveryStage::Arrived, DeliveryStage::Handover,
    ];

    /** What a hidden phone number or email becomes. */
    public const HIDDEN = '•••';

    public function __construct(
        private readonly EventBus $events,
        private readonly AuditLogger $audit,
    ) {}

    // ------------------------------------------------------- finding a chat --

    /**
     * The chat of one of the customer's own orders: its delivery as it is
     * now. Someone else's order is "not found"; an order with no driver yet
     * has nobody to write to.
     */
    public function forCustomer(User $user, string $orderPublicId): Delivery
    {
        $own = fn (Builder $q) => $q->where('public_id', $orderPublicId)
            ->whereHas('customer', fn (Builder $c) => $c->where('user_id', $user->getKey()));

        $delivery = Delivery::query()->whereHas('order', $own)->orderByDesc('id')->first();

        // No delivery yet: as for calls, nothing to find.
        if ($delivery === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        if ($delivery->getAttribute('driver_id') === null) {
            throw self::refused('no_driver');
        }

        return $delivery;
    }

    /** The chat of a delivery the driver carries (or just carried). */
    public function forDriver(Driver $driver, string $deliveryPublicId): Delivery
    {
        $delivery = Delivery::query()
            ->where('public_id', $deliveryPublicId)
            ->where('driver_id', $driver->getKey())
            ->first();

        if ($delivery === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return $delivery;
    }

    /**
     * Under way, or delivered or cancelled no more than the window ago. A
     * delivery taken from this driver (reassigned) is closed for good.
     */
    public function isOpen(Delivery $delivery): bool
    {
        return $this->closedBecause($delivery) === null;
    }

    private function closedBecause(Delivery $delivery): ?string
    {
        $stage = $delivery->stageValue();

        if (in_array($stage, self::WORKING, true)) {
            return null;
        }

        $endedAt = match ($stage) {
            DeliveryStage::Delivered => $delivery->getAttribute('delivered_at'),
            DeliveryStage::Cancelled => $delivery->getAttribute('cancelled_at'),
            default => null,
        };

        $window = (int) config('chat.window_minutes_after', 30);

        if ($endedAt instanceof Carbon && $endedAt->greaterThanOrEqualTo(now()->subMinutes($window))) {
            return null;
        }

        return $stage === DeliveryStage::Reassigned ? 'not_party' : 'window_closed';
    }

    private function assertOpen(Delivery $delivery): void
    {
        $reason = $this->closedBecause($delivery);

        if ($reason !== null) {
            throw self::refused($reason);
        }
    }

    // -------------------------------------------------------------- reading --

    /**
     * The conversation as one side sees it: the messages after the given id
     * (all of them from 0), how many from the other side are unread, whether
     * it is still open, the other person's first name and the quick replies.
     *
     * @return array<string, mixed>
     */
    public function conversation(Delivery $delivery, string $role, int $after = 0): array
    {
        $this->assertOpen($delivery);

        $messages = DeliveryChatMessage::query()
            ->where('delivery_id', $delivery->getKey())
            ->where('id', '>', max(0, $after))
            ->orderBy('id')
            ->limit(200)
            ->get();

        return [
            'open' => true,
            'me' => $role,
            'other' => ['role' => self::otherRole($role), 'first_name' => $this->firstNameOf($delivery, self::otherRole($role))],
            'unread' => $this->unread($delivery, $role),
            'quick_replies' => array_map(fn (string $code): array => [
                'code' => $code, 'text' => self::quickReplyText($code),
            ], self::QUICK_REPLIES[$role]),
            'messages' => $messages->map(fn (DeliveryChatMessage $m): array => self::present($m, $role))->values()->all(),
            // Masked numbers are said, so neither side wonders where theirs went.
            'privacy_note' => __('Phone numbers and email addresses are hidden in messages.'),
        ];
    }

    /**
     * For the button on the order (customer) or the delivery (driver):
     * whether the chat can be opened now, and how many messages from the
     * other side wait unread - the badge. Closed (no driver yet, past the
     * window, or the order-chat switch off for this person): no button.
     *
     * @return array{available: bool, unread: int}
     */
    public function badge(Delivery $delivery, string $role): array
    {
        $closed = ['available' => false, 'unread' => 0];

        if ($delivery->getAttribute('driver_id') === null || ! $this->isOpen($delivery)) {
            return $closed;
        }

        $user = User::query()->find($this->party($delivery, $role)['user_id']);

        if (! $user instanceof User || ! app(FeatureFlags::class)->active('order-chat', $user)) {
            return $closed;
        }

        return ['available' => true, 'unread' => $this->unread($delivery, $role)];
    }

    /** Messages from the other side not read yet. */
    public function unread(Delivery $delivery, string $role): int
    {
        return DeliveryChatMessage::query()
            ->where('delivery_id', $delivery->getKey())
            ->where('sender_role', self::otherRole($role))
            ->whereNull('read_at')
            ->count();
    }

    /**
     * One message as one side sees it.
     *
     * @return array<string, mixed>
     */
    public static function present(DeliveryChatMessage $message, ?string $role): array
    {
        $quick = $message->quick_reply;

        return [
            'id' => (int) $message->getKey(),
            'public_id' => $message->public_id,
            'from' => $message->sender_role,
            'mine' => $role !== null && $message->sender_role === $role,
            'text' => $quick !== null ? self::quickReplyText($quick) : (string) $message->body,
            'quick_reply' => $quick,
            'masked' => $message->masked,
            'client_id' => $message->getAttribute('client_id'),
            'sent_at' => $message->created_at->toIso8601String(),
            'read_at' => $message->read_at?->toIso8601String(),
        ];
    }

    // -------------------------------------------------------------- sending --

    /**
     * Send a message: free text (numbers and emails hidden) or a quick
     * reply. A message resent with the same client id is kept once and the
     * first one is returned.
     */
    public function send(Delivery $delivery, string $role, User $sender, ?string $text, ?string $quickReply, ?string $clientId = null): DeliveryChatMessage
    {
        $text = $text === null ? null : trim($text);

        if ($quickReply !== null && ! in_array($quickReply, self::QUICK_REPLIES[$role], true)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['quick_reply' => [__('Choose a message from the list.')]]);
        }

        if ($quickReply === null && ($text === null || $text === '')) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['text' => [__('Write a message.')]]);
        }

        [$body, $masked] = $quickReply !== null ? [null, false] : self::mask((string) $text);

        if ($clientId !== null) {
            $existing = DeliveryChatMessage::query()->where('delivery_id', $delivery->getKey())
                ->where('sender_role', $role)->where('client_id', $clientId)->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        try {
            $message = DB::transaction(function () use ($delivery, $role, $sender, $body, $quickReply, $masked, $clientId): DeliveryChatMessage {
                /** @var Delivery $locked */
                $locked = Delivery::query()->whereKey($delivery->getKey())->lockForUpdate()->firstOrFail();

                $this->assertOpen($locked);
                $this->assertParty($locked, $role, $sender);

                $limit = (int) config('chat.max_messages_per_delivery', 300);
                if (DeliveryChatMessage::query()->where('delivery_id', $locked->getKey())->count() >= $limit) {
                    throw self::refused('too_many_messages');
                }

                return DeliveryChatMessage::create([
                    'delivery_id' => $locked->getKey(),
                    'order_id' => (int) $locked->getAttribute('order_id'),
                    'sender_role' => $role,
                    'sender_user_id' => (int) $sender->getKey(),
                    'body' => $body,
                    'quick_reply' => $quickReply,
                    'masked' => $masked,
                    'client_id' => $clientId,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // The same message sent twice at the same moment.
            return DeliveryChatMessage::query()->where('delivery_id', $delivery->getKey())
                ->where('sender_role', $role)->where('client_id', $clientId)->firstOrFail();
        }

        $this->tellOtherSide($delivery, $role, $message);

        return $message;
    }

    /**
     * Mark the other side's messages read, up to and including the given id.
     * They see the "Read" tick. Returns how many were marked.
     */
    public function markRead(Delivery $delivery, string $role, int $upTo): int
    {
        $this->assertOpen($delivery);

        $marked = DeliveryChatMessage::query()
            ->where('delivery_id', $delivery->getKey())
            ->where('sender_role', self::otherRole($role))
            ->whereNull('read_at')
            ->where('id', '<=', $upTo)
            ->update(['read_at' => now()]);

        if ($marked > 0) {
            $this->events->nudge('chat.read', $this->ids($delivery) + ['up_to' => $upTo, 'by' => $role],
                [$this->audience($delivery, self::otherRole($role))]);
        }

        return $marked;
    }

    /** "Typing…" on the other phone: a nudge on the socket, nothing stored. */
    public function typing(Delivery $delivery, string $role): void
    {
        $this->assertOpen($delivery);

        $this->events->nudge('chat.typing', $this->ids($delivery) + ['by' => $role],
            [$this->audience($delivery, self::otherRole($role))]);
    }

    // -------------------------------------------------------------- support --

    /**
     * Every message of an order, for support in the console. Each reading
     * is audited, with the reason the administrator gave.
     *
     * @return Collection<int, DeliveryChatMessage>
     */
    public function forSupport(Model $order, User $admin, ?string $reason): Collection
    {
        $messages = DeliveryChatMessage::query()
            ->where('order_id', $order->getKey())
            ->orderBy('id')
            ->limit(1000)
            ->get();

        $this->audit->record('chat.viewed', $order, $admin, $reason, after: [
            'order' => (string) $order->getAttribute('reference'),
            'messages' => $messages->count(),
        ]);

        return $messages;
    }

    // -------------------------------------------------------------- tidying --

    /** Delete messages past the retention period. Returns how many. */
    public function prune(): int
    {
        $days = max(1, (int) config('chat.retention_days', 30));
        $deleted = 0;

        do {
            $ids = DeliveryChatMessage::query()->where('created_at', '<', now()->subDays($days))->limit(1000)->pluck('id');
            $deleted += $ids->isEmpty() ? 0 : DeliveryChatMessage::query()->whereIn('id', $ids)->delete();
        } while ($ids->count() === 1000);

        return $deleted;
    }

    // -------------------------------------------------------------- helpers --

    /**
     * Hide phone numbers and email addresses. Returns the text and whether
     * anything was hidden.
     *
     * A phone number: seven or more digits, with or without +, spaces, dots,
     * dashes, slashes or brackets between them ("+243 81 234 5678",
     * "0812-345-678"). Shorter numbers - an order reference, a price, a
     * house number - are left alone. An email: anything@anything.tld, also
     * written with " at " / " dot " or (at) / [at].
     *
     * @return array{0: string, 1: bool}
     */
    public static function mask(string $text): array
    {
        $patterns = [
            // Emails, also "name (at) mail (dot) com" and "name at mail dot com".
            '/[\p{L}0-9._%+\-]+\s*(?:@|\(at\)|\[at\]|\sat\s)\s*[\p{L}0-9\-]+(?:\s*(?:\.|\(dot\)|\[dot\]|\sdot\s)\s*[\p{L}0-9\-]+)*\s*(?:\.|\(dot\)|\[dot\]|\sdot\s)\s*[a-z]{2,}\b/iu',
            // Phone numbers: 7 or more digits, separators allowed between them.
            '/\+?(?:\d[\s.\-\/()]{0,3}){6,}\d/u',
        ];

        $masked = false;
        foreach ($patterns as $pattern) {
            $text = (string) preg_replace_callback($pattern, function () use (&$masked): string {
                $masked = true;

                return self::HIDDEN;
            }, $text);
        }

        return [$text, $masked];
    }

    /** A quick reply in the reader's language. */
    public static function quickReplyText(string $code): string
    {
        return match ($code) {
            'on_my_way' => __('On my way'),
            'outside' => __("I'm outside"),
            'cant_find_address' => __("I can't find the address"),
            'at_restaurant' => __('Waiting for your order at the restaurant'),
            'leave_at_door' => __('Leave it at the door'),
            'coming_down' => __("I'm coming"),
            'wait_please' => __('Please wait a moment'),
            default => $code,
        };
    }

    public static function otherRole(string $role): string
    {
        return $role === 'driver' ? 'customer' : 'driver';
    }

    /** The sender must be the person their side stands for. */
    private function assertParty(Delivery $delivery, string $role, User $sender): void
    {
        $expected = $this->party($delivery, $role)['user_id'];

        if ($expected === 0 || $expected !== (int) $sender->getKey()) {
            throw DomainException::of(ErrorCode::NotFound);
        }
    }

    /** The other side's live channel nudge, and a push for a closed app. */
    private function tellOtherSide(Delivery $delivery, string $role, DeliveryChatMessage $message): void
    {
        $other = self::otherRole($role);
        $ids = $this->ids($delivery);

        $this->events->nudge('chat.message', $ids + ['message_id' => (int) $message->getKey()], [$this->audience($delivery, $other)]);

        $userId = $this->party($delivery, $other)['user_id'];

        if ($userId === 0) {
            return;
        }

        $name = $this->firstNameOf($delivery, $role);
        $quick = $message->quick_reply;

        // A quick reply is worded in the reader's language; free text is
        // sent as written (numbers already hidden), cut to fit a push.
        $this->events->notify(
            $userId,
            $other,
            [EventBus::translatable('Message from :name'), $quick !== null ? self::quickReplyKey($quick) : EventBus::translatable(':text')],
            ['name' => $name === '' ? __('Your driver') : $name, 'text' => mb_strimwidth((string) $message->body, 0, 140, '…')],
            ['type' => 'chat.message'] + array_map('strval', $ids),
            inbox: false,
        );
    }

    /** The untranslated words of a quick reply, for a push worded per reader. */
    private static function quickReplyKey(string $code): string
    {
        return match ($code) {
            'on_my_way' => EventBus::translatable('On my way'),
            'outside' => EventBus::translatable("I'm outside"),
            'cant_find_address' => EventBus::translatable("I can't find the address"),
            'at_restaurant' => EventBus::translatable('Waiting for your order at the restaurant'),
            'leave_at_door' => EventBus::translatable('Leave it at the door'),
            'coming_down' => EventBus::translatable("I'm coming"),
            'wait_please' => EventBus::translatable('Please wait a moment'),
            default => $code,
        };
    }

    /** @return array{order_id: string, delivery_id: string} */
    private function ids(Delivery $delivery): array
    {
        return [
            'order_id' => $this->party($delivery, 'customer')['order_public_id'],
            'delivery_id' => (string) $delivery->getAttribute('public_id'),
        ];
    }

    /** @return array{0: string, 1: int} */
    private function audience(Delivery $delivery, string $role): array
    {
        if ($role === 'driver') {
            return ['driver', (int) $delivery->getAttribute('driver_id')];
        }

        return ['customer', $this->party($delivery, 'customer')['id']];
    }

    /** The first name of one side, all the other side is ever shown. */
    private function firstNameOf(Delivery $delivery, string $role): string
    {
        return DeliveryCalls::firstName($this->party($delivery, $role)['name']);
    }

    /** @var array<int, array<string, array{id: int, user_id: int, name: string, order_public_id: string}>> */
    private array $parties = [];

    /**
     * Who one side of a delivery is, read once per delivery and request.
     *
     * @return array{id: int, user_id: int, name: string, order_public_id: string}
     */
    private function party(Delivery $delivery, string $role): array
    {
        $key = (int) $delivery->getKey();

        if (! isset($this->parties[$key])) {
            $order = $delivery->order()->with('customer')->first();
            $customer = $order?->getRelationValue('customer');
            $driver = Driver::query()->whereKey($delivery->getAttribute('driver_id'))->with('user')->first();
            $orderId = (string) ($order?->getAttribute('public_id') ?? '');

            $this->parties[$key] = [
                'customer' => [
                    'id' => $customer instanceof Model ? (int) $customer->getKey() : 0,
                    'user_id' => $customer instanceof Model ? (int) $customer->getAttribute('user_id') : 0,
                    'name' => $customer instanceof Model ? (string) $customer->getAttribute('name') : '',
                    'order_public_id' => $orderId,
                ],
                'driver' => [
                    'id' => (int) ($driver?->getKey() ?? 0),
                    'user_id' => (int) ($driver?->getAttribute('user_id') ?? 0),
                    'name' => (string) ($driver?->getRelationValue('user')?->getAttribute('name') ?? ''),
                    'order_public_id' => $orderId,
                ],
            ];
        }

        return $this->parties[$key][$role];
    }

    /** @param  array<string, mixed>  $details */
    private static function refused(string $reason, array $details = []): DomainException
    {
        $messages = [
            'window_closed' => __('Messages are possible during the delivery and up to 30 minutes after it.'),
            'no_driver' => __('There is no driver to write to yet.'),
            'not_party' => __('This delivery is no longer yours.'),
            'too_many_messages' => __('This chat is full. Call instead, or ask support for help.'),
        ];

        return DomainException::of(ErrorCode::ChatNotAllowed, ['reason' => $reason] + $details, $messages[$reason] ?? null);
    }
}
