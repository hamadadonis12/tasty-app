<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Application\Realtime\EventBus;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderContactFacts;
use App\Domain\Orders\OrderContacts;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\OrderChatMessage;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Messages between a restaurant and an order's driver or customer (owner
 * request, Dec 2026), beside the customer-driver chat (DeliveryChat).
 *
 * Two threads per order, each with two sides:
 * - "driver": the restaurant and the driver carrying the order. Either side
 *   may write first. Tied to the delivery, so a driver the order was taken
 *   from no longer sees it.
 * - "customer": the restaurant and the customer. Only the restaurant may
 *   start it; the customer can answer once the restaurant has written, never
 *   open it ("customer to restaurant: no").
 *
 * The same rules as the customer-driver chat: phone numbers and emails are
 * hidden before a message is stored, the text is encrypted at rest and
 * deleted after 30 days (chat:prune), and a thread closes 30 minutes after
 * the order was delivered or cancelled. Who on the restaurant side may write
 * (anyone with access to the branch) is checked by the caller.
 *
 * Each message nudges the other side's live channel (the branch, the
 * driver, the customer) and sends a push to an app that is closed.
 */
final class RestaurantChat
{
    /** Ready-made messages, one tap each, per side and thread. */
    public const QUICK_REPLIES = [
        'restaurant.driver' => ['ready_in_10', 'order_ready', 'come_to_counter'],
        'restaurant.customer' => ['ready_in_10', 'item_ran_out', 'driver_on_way'],
        'driver.driver' => ['on_my_way_restaurant', 'at_restaurant_now', 'cant_find_restaurant'],
        'customer.customer' => ['thanks', 'ok_swap', 'please_call'],
    ];

    /** The stages during which the driver is working the delivery. */
    private const WORKING = [
        DeliveryStage::Assigned, DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant,
        DeliveryStage::PickedUp, DeliveryStage::ToCustomer, DeliveryStage::Arrived, DeliveryStage::Handover,
    ];

    public function __construct(
        private readonly EventBus $events,
        private readonly OrderContacts $orders,
    ) {}

    // ---------------------------------------------------------------- finding --

    /** The order of a restaurant's branch, for its staff (access checked by the caller). */
    public function orderForBranch(string $orderPublicId): OrderContactFacts
    {
        $order = $this->orders->byPublicId($orderPublicId);

        if ($order === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return $order;
    }

    /**
     * The order of a delivery this driver carries (or just carried).
     *
     * @return array{0: OrderContactFacts, 1: Delivery}
     */
    public function orderForDriver(Driver $driver, string $deliveryPublicId): array
    {
        $delivery = Delivery::query()->where('public_id', $deliveryPublicId)
            ->where('driver_id', $driver->getKey())->first();

        if ($delivery === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $order = $this->orders->byId((int) $delivery->getAttribute('order_id'));
        if ($order === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return [$order, $delivery];
    }

    /** One of the customer's own orders. */
    public function orderForCustomer(User $user, string $orderPublicId): OrderContactFacts
    {
        $order = $this->orders->ofCustomerUser((int) $user->getKey(), $orderPublicId);

        if ($order === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return $order;
    }

    /** The delivery whose driver the restaurant talks to: the latest with a driver. */
    public function currentDelivery(OrderContactFacts $order): ?Delivery
    {
        return Delivery::query()->where('order_id', $order->id)->whereNotNull('driver_id')
            ->whereNot('stage', DeliveryStage::Reassigned->value)->orderByDesc('id')->first();
    }

    // ---------------------------------------------------------------- reading --

    /**
     * One thread as one side sees it: messages after an id, unread count,
     * whether it is open, whether this side may write, the other side's first
     * name and the quick replies.
     *
     * @return array<string, mixed>
     */
    public function conversation(OrderContactFacts $order, string $thread, string $role, int $after = 0, ?Delivery $delivery = null): array
    {
        self::assertSide($thread, $role);
        $delivery ??= $thread === 'driver' ? $this->currentDelivery($order) : null;
        $closed = $this->closedBecause($order, $thread, $delivery);

        $messages = $this->messages($order, $thread, $delivery)
            ->where('id', '>', max(0, $after))->orderBy('id')->limit(200)->get();

        $other = self::otherRole($thread, $role);

        return [
            'thread' => $thread,
            'open' => $closed === null,
            'closed_because' => $closed,
            'me' => $role,
            // The customer only answers; the restaurant and the driver may write first.
            'can_write' => $closed === null && ($role !== 'customer' || $this->restaurantHasWritten($order)),
            'other' => ['role' => $other, 'first_name' => $this->firstNameOf($order, $other, $delivery)],
            'unread' => $this->unread($order, $thread, $role, $delivery),
            'quick_replies' => array_map(fn (string $code): array => ['code' => $code, 'text' => self::quickReplyText($code)],
                self::QUICK_REPLIES["{$role}.{$thread}"] ?? []),
            'messages' => $messages->map(fn (OrderChatMessage $m): array => self::present($m, $role))->values()->all(),
            'privacy_note' => __('Phone numbers and email addresses are hidden in messages.'),
        ];
    }

    /**
     * Unread counts for the restaurant's order page: one per thread.
     *
     * @return array{driver: int, customer: int}
     */
    public function restaurantUnread(OrderContactFacts $order): array
    {
        $delivery = $this->currentDelivery($order);

        return [
            'driver' => $delivery === null ? 0 : $this->unread($order, 'driver', 'restaurant', $delivery),
            'customer' => $this->unread($order, 'customer', 'restaurant', null),
        ];
    }

    /** Messages from the other side not read yet. */
    public function unread(OrderContactFacts $order, string $thread, string $role, ?Delivery $delivery): int
    {
        return $this->messages($order, $thread, $delivery)
            ->where('sender_role', self::otherRole($thread, $role))->whereNull('read_at')->count();
    }

    /** Whether the restaurant has opened the customer thread (the customer may then answer). */
    public function restaurantHasWritten(OrderContactFacts $order): bool
    {
        return OrderChatMessage::query()->where('order_id', $order->id)
            ->where('thread', 'customer')->where('sender_role', 'restaurant')->exists();
    }

    /** @return array<string, mixed> */
    public static function present(OrderChatMessage $message, ?string $role): array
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

    // ---------------------------------------------------------------- sending --

    public function send(OrderContactFacts $order, string $thread, string $role, User $sender, ?string $text, ?string $quickReply, ?string $clientId = null, ?Delivery $delivery = null): OrderChatMessage
    {
        self::assertSide($thread, $role);
        $text = $text === null ? null : trim($text);

        if ($quickReply !== null && ! in_array($quickReply, self::QUICK_REPLIES["{$role}.{$thread}"] ?? [], true)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['quick_reply' => [__('Choose a message from the list.')]]);
        }
        if ($quickReply === null && ($text === null || $text === '')) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['text' => [__('Write a message.')]]);
        }

        [$body, $masked] = $quickReply !== null ? [null, false] : DeliveryChat::mask((string) $text);

        if ($clientId !== null) {
            $existing = OrderChatMessage::query()->where('order_id', $order->id)->where('thread', $thread)
                ->where('sender_role', $role)->where('client_id', $clientId)->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        try {
            $message = DB::transaction(function () use ($order, $thread, $role, $sender, $body, $quickReply, $masked, $clientId, $delivery): OrderChatMessage {
                // One writer at a time per order: the limit and the
                // customer's "restaurant first" rule are checked under it.
                DB::statement('select pg_advisory_xact_lock(?)', [crc32('order_chat:'.$order->id)]);
                $locked = $order;
                $delivery ??= $thread === 'driver' ? $this->currentDelivery($locked) : null;

                $reason = $this->closedBecause($locked, $thread, $delivery);
                if ($reason !== null) {
                    throw self::refused($reason);
                }
                if ($role === 'customer' && ! $this->restaurantHasWritten($locked)) {
                    throw self::refused('restaurant_starts');
                }
                if ($role === 'driver' && (int) $delivery?->getAttribute('driver_id') !== (int) Driver::query()->where('user_id', $sender->getKey())->value('id')) {
                    throw DomainException::of(ErrorCode::NotFound);
                }

                $limit = (int) config('chat.max_messages_per_delivery', 300);
                if ($this->messages($locked, $thread, $delivery)->count() >= $limit) {
                    throw self::refused('too_many_messages');
                }

                return OrderChatMessage::create([
                    'order_id' => $locked->id,
                    'branch_id' => $locked->branchId,
                    'delivery_id' => $thread === 'driver' ? $delivery?->getKey() : null,
                    'thread' => $thread,
                    'sender_role' => $role,
                    'sender_user_id' => (int) $sender->getKey(),
                    'body' => $body,
                    'quick_reply' => $quickReply,
                    'masked' => $masked,
                    'client_id' => $clientId,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            return OrderChatMessage::query()->where('order_id', $order->id)->where('thread', $thread)
                ->where('sender_role', $role)->where('client_id', $clientId)->firstOrFail();
        }

        $this->tellOtherSide($order, $thread, $role, $message, $delivery ?? ($thread === 'driver' ? $this->currentDelivery($order) : null));

        return $message;
    }

    /** Mark the other side's messages read, up to an id. */
    public function markRead(OrderContactFacts $order, string $thread, string $role, int $upTo, ?Delivery $delivery = null): int
    {
        self::assertSide($thread, $role);
        $delivery ??= $thread === 'driver' ? $this->currentDelivery($order) : null;

        $marked = $this->messages($order, $thread, $delivery)
            ->where('sender_role', self::otherRole($thread, $role))->whereNull('read_at')
            ->where('id', '<=', $upTo)->update(['read_at' => now()]);

        if ($marked > 0) {
            $audience = $this->audience($order, self::otherRole($thread, $role), $delivery);
            if ($audience !== null) {
                $this->events->nudge('order_chat.read', ['order_id' => $order->publicId, 'thread' => $thread, 'up_to' => $upTo], [$audience]);
            }
        }

        return $marked;
    }

    // ---------------------------------------------------------------- helpers --

    /** @return Builder<OrderChatMessage> */
    private function messages(OrderContactFacts $order, string $thread, ?Delivery $delivery): Builder
    {
        $query = OrderChatMessage::query()->where('order_id', $order->id)->where('thread', $thread);

        // The driver thread shows the current delivery only.
        return $thread === 'driver' ? $query->where('delivery_id', $delivery?->getKey() ?? 0) : $query;
    }

    private function closedBecause(OrderContactFacts $order, string $thread, ?Delivery $delivery): ?string
    {
        $window = (int) config('chat.window_minutes_after', 30);

        if ($thread === 'driver') {
            if ($delivery === null) {
                return 'no_driver';
            }
            $stage = $delivery->stageValue();
            if (in_array($stage, self::WORKING, true)) {
                return null;
            }
            $endedAt = match ($stage) {
                DeliveryStage::Delivered => $delivery->getAttribute('delivered_at'),
                DeliveryStage::Cancelled => $delivery->getAttribute('cancelled_at'),
                default => null,
            };

            return $endedAt instanceof Carbon && $endedAt->greaterThanOrEqualTo(now()->subMinutes($window)) ? null : 'window_closed';
        }

        $until = $order->contactOpenUntil($window);
        if ($until === null) {
            return $order->status === null || $order->status->value === 'scheduled' ? 'not_started' : 'window_closed';
        }

        return $until->greaterThanOrEqualTo(now()) ? null : 'window_closed';
    }

    private function tellOtherSide(OrderContactFacts $order, string $thread, string $role, OrderChatMessage $message, ?Delivery $delivery): void
    {
        $other = self::otherRole($thread, $role);
        $ids = ['order_id' => $order->publicId, 'thread' => $thread, 'message_id' => (int) $message->getKey()];
        $audience = $this->audience($order, $other, $delivery);

        if ($audience !== null) {
            $this->events->nudge('order_chat.message', $ids, [$audience]);
        }

        // The branch has no single person to push: its portal hears the nudge
        // and rings. The driver and the customer get a push for a closed app.
        if ($other === 'restaurant') {
            return;
        }

        $userId = match ($other) {
            'driver' => (int) Driver::query()->whereKey($delivery?->getAttribute('driver_id'))->value('user_id'),
            default => $order->customerUserId,
        };
        if ($userId === 0) {
            return;
        }

        $quick = $message->quick_reply;
        $this->events->notify(
            $userId,
            $other,
            [EventBus::translatable('Message from :name'), $quick !== null ? self::quickReplyKey($quick) : EventBus::translatable(':text')],
            ['name' => $order->branchName !== '' ? $order->branchName : __('the restaurant'), 'text' => mb_strimwidth((string) $message->body, 0, 140, '…')],
            ['type' => 'order_chat.message'] + array_map('strval', $ids),
            inbox: false,
        );
    }

    /** @return array{0: string, 1: int}|null */
    private function audience(OrderContactFacts $order, string $role, ?Delivery $delivery): ?array
    {
        return match ($role) {
            'restaurant' => ['branch', $order->branchId],
            'driver' => $delivery?->getAttribute('driver_id') === null ? null : ['driver', (int) $delivery->getAttribute('driver_id')],
            default => ['customer', $order->customerId],
        };
    }

    private function firstNameOf(OrderContactFacts $order, string $role, ?Delivery $delivery): string
    {
        return match ($role) {
            // The branch's name: the driver and the customer talk to the restaurant, not a person.
            'restaurant' => $order->branchName,
            'driver' => DeliveryCalls::firstName((string) (Driver::query()->whereKey($delivery?->getAttribute('driver_id'))->with('user')->first()?->getRelationValue('user')?->getAttribute('name') ?? '')),
            default => DeliveryCalls::firstName($order->customerName),
        };
    }

    private static function assertSide(string $thread, string $role): void
    {
        $ok = ($thread === 'driver' && in_array($role, ['restaurant', 'driver'], true))
            || ($thread === 'customer' && in_array($role, ['restaurant', 'customer'], true));

        if (! $ok) {
            throw DomainException::of(ErrorCode::NotFound);
        }
    }

    public static function otherRole(string $thread, string $role): string
    {
        return $role === 'restaurant' ? $thread : 'restaurant';
    }

    public static function quickReplyText(string $code): string
    {
        return match ($code) {
            'ready_in_10' => __('Ready in 10 minutes'),
            'order_ready' => __('The order is ready'),
            'come_to_counter' => __('Come to the counter, please'),
            'item_ran_out' => __('Something ran out, can we swap it?'),
            'driver_on_way' => __('Your driver is on the way'),
            'on_my_way_restaurant' => __('On my way to you'),
            'at_restaurant_now' => __("I'm at the restaurant"),
            'cant_find_restaurant' => __("I can't find the restaurant"),
            'thanks' => __('Thank you'),
            'ok_swap' => __('OK, swap it'),
            'please_call' => __('Please call me'),
            default => $code,
        };
    }

    private static function quickReplyKey(string $code): string
    {
        return match ($code) {
            'ready_in_10' => EventBus::translatable('Ready in 10 minutes'),
            'order_ready' => EventBus::translatable('The order is ready'),
            'come_to_counter' => EventBus::translatable('Come to the counter, please'),
            'item_ran_out' => EventBus::translatable('Something ran out, can we swap it?'),
            'driver_on_way' => EventBus::translatable('Your driver is on the way'),
            'on_my_way_restaurant' => EventBus::translatable('On my way to you'),
            'at_restaurant_now' => EventBus::translatable("I'm at the restaurant"),
            'cant_find_restaurant' => EventBus::translatable("I can't find the restaurant"),
            'thanks' => EventBus::translatable('Thank you'),
            'ok_swap' => EventBus::translatable('OK, swap it'),
            'please_call' => EventBus::translatable('Please call me'),
            default => $code,
        };
    }

    /** @param  array<string, mixed>  $details */
    private static function refused(string $reason, array $details = []): DomainException
    {
        $messages = [
            'window_closed' => __('Messages are possible until 30 minutes after the order ends.'),
            'no_driver' => __('There is no driver to write to yet.'),
            'not_started' => __('This order has not started yet.'),
            'restaurant_starts' => __('The restaurant writes first. You can answer its message here.'),
            'too_many_messages' => __('This chat is full. Call instead, or ask support for help.'),
        ];

        return DomainException::of(ErrorCode::ChatNotAllowed, ['reason' => $reason] + $details, $messages[$reason] ?? null);
    }
}
