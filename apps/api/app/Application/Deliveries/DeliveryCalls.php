<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Application\Audit\AuditLogger;
use App\Application\Features\FeatureFlags;
use App\Application\Realtime\EventBus;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\DriverCallWindow;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Events\CallRinging;
use App\Events\CallStopped;
use App\Models\CallSession;
use App\Models\CallSignal;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * In-app calls between an order's customer and its driver, like Keeta: over
 * the internet, inside the apps, never through a phone number
 * (docs/ops/in-app-calls.md).
 *
 * The rules, all decided here and nowhere in the apps:
 * - only the order's customer and the driver carrying it, never anyone
 *   else, and never a driver the order was taken away from;
 * - only while the delivery is under way, and up to 30 minutes after it was
 *   delivered or cancelled (calls.window_minutes_after);
 * - one call at a time per delivery and per person;
 * - who called whom, when and for how long is kept and audited; the sound
 *   never passes through or stays on our servers, and the technical
 *   messages that connect the phones are deleted when the call ends.
 *
 * Signalling (how the two phones agree to connect) goes through this API,
 * not phone-to-phone over the socket: each side posts its WebRTC offer,
 * answer and network candidates here and reads the other side's back. The
 * live-update socket only nudges ("call.signal": something is waiting), so a
 * phone whose socket is down still connects, by reading. Doing it here keeps
 * every message behind the same who-may-call check, size limit and rate
 * limit, which messages relayed between apps on the socket would not have.
 *
 * The customer's order and tracking say until when the customer may call
 * (`calls_allowed_until`, DriverCallWindow), worked out by the same rule
 * (openUntil) the call endpoint checks, so the app shows the call-back row
 * exactly while a call would be let through.
 */
final class DeliveryCalls implements DriverCallWindow
{
    /** Why a call ended, as an app may say it. */
    public const END_REASONS = ['hangup', 'failed', 'network'];

    /** What a signal may be. */
    public const SIGNAL_KINDS = ['offer', 'answer', 'candidate'];

    /** The stages during which the driver is working the delivery. */
    private const WORKING = [
        DeliveryStage::Assigned, DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant,
        DeliveryStage::PickedUp, DeliveryStage::ToCustomer, DeliveryStage::Arrived, DeliveryStage::Handover,
    ];

    /** The switch the call routes sit behind (routes/api_calls.php). */
    public const FEATURE = 'in-app-calls';

    public function __construct(
        private readonly EventBus $events,
        private readonly AuditLogger $audit,
        private readonly FeatureFlags $flags,
    ) {}

    // ------------------------------------------------------------- starting --

    /** The customer calls the driver of one of their own orders. */
    public function startAsCustomer(User $user, string $orderPublicId): CallSession
    {
        // The customer's own order only, scoped in the query: someone else's
        // order is "not found", as everywhere in the customer API.
        $delivery = self::callableDelivery()
            ->whereHas('order', fn (Builder $q) => $q->where('public_id', $orderPublicId)
                ->whereHas('customer', fn (Builder $c) => $c->where('user_id', $user->getKey())))
            ->first();

        if ($delivery === null) {
            // An order with no driver yet has nobody to call.
            $known = Delivery::query()->whereHas('order', fn (Builder $q) => $q->where('public_id', $orderPublicId)
                ->whereHas('customer', fn (Builder $c) => $c->where('user_id', $user->getKey())))->exists();

            throw $known ? self::refused('no_driver') : DomainException::of(ErrorCode::NotFound);
        }

        return $this->start($delivery, 'customer', $user);
    }

    /** The driver calls the customer of a delivery they carry (or just carried). */
    public function startAsDriver(Driver $driver, string $deliveryPublicId): CallSession
    {
        $delivery = Delivery::query()
            ->where('public_id', $deliveryPublicId)
            ->where('driver_id', $driver->getKey())
            ->first();

        if ($delivery === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $user = $driver->getRelationValue('user') ?? $driver->user()->first();

        if (! $user instanceof User) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        return $this->start($delivery, 'driver', $user);
    }

    private function start(Delivery $delivery, string $callerRole, User $caller): CallSession
    {
        $this->expireStale();

        return DB::transaction(function () use ($delivery, $callerRole, $caller): CallSession {
            /** @var Delivery $delivery */
            $delivery = Delivery::query()->whereKey($delivery->getKey())->lockForUpdate()->firstOrFail();

            $this->assertWithinWindow($delivery);

            $order = $delivery->order()->with('customer')->firstOrFail();
            $customer = $order->getRelationValue('customer');
            $customerUserId = $customer instanceof Model ? (int) $customer->getAttribute('user_id') : 0;
            $customerName = $customer instanceof Model ? (string) $customer->getAttribute('name') : '';
            $driverUser = Driver::query()->whereKey($delivery->getAttribute('driver_id'))->with('user')->first()?->getRelationValue('user');

            if ($customerUserId === 0 || ! $driverUser instanceof User) {
                throw self::refused('no_party');
            }

            $driverUserId = (int) $driverUser->getKey();
            $calleeUserId = $callerRole === 'customer' ? $driverUserId : $customerUserId;

            // Belt and braces: the caller must be the party they claim to be.
            if ((int) $caller->getKey() !== ($callerRole === 'customer' ? $customerUserId : $driverUserId)) {
                throw DomainException::of(ErrorCode::NotFound);
            }

            // One call at a time, for this delivery and for each person.
            $busy = CallSession::query()
                ->whereIn('status', CallSession::LIVE)
                ->where(fn (Builder $q) => $q->where('delivery_id', $delivery->getKey())
                    ->orWhereIn('caller_user_id', [$customerUserId, $driverUserId])
                    ->orWhereIn('callee_user_id', [$customerUserId, $driverUserId]))
                ->exists();

            if ($busy) {
                throw self::refused('busy');
            }

            try {
                $call = CallSession::create([
                    'delivery_id' => $delivery->getKey(),
                    'order_id' => $order->getKey(),
                    'driver_id' => (int) $delivery->getAttribute('driver_id'),
                    'caller_role' => $callerRole,
                    'caller_user_id' => (int) $caller->getKey(),
                    'callee_user_id' => $calleeUserId,
                    'status' => CallSession::RINGING,
                    'ringing_until' => now()->addSeconds(max(10, (int) config('calls.ring_seconds', 45))),
                ]);
            } catch (UniqueConstraintViolationException) {
                // The other person pressed "Call" at the same moment.
                throw self::refused('busy');
            }

            $callerName = $callerRole === 'customer'
                ? self::firstName($customerName)
                : self::firstName((string) $driverUser->getAttribute('name'));
            $reference = (string) $order->getAttribute('reference');

            $this->audit->record('call.started', $call, $caller, after: [
                'order' => $reference,
                'caller' => $callerRole,
            ]);

            $this->events->publish('call.ringing', [
                'call_id' => $call->public_id,
                'caller' => $callerRole,
                'caller_name' => $callerName,
                'order_reference' => $reference,
            ], [$this->audience($call, CallSession::otherRole($callerRole))]);

            event(new CallRinging(
                calleeUserId: $calleeUserId,
                app: CallSession::otherRole($callerRole),
                callId: (string) $call->public_id,
                callerName: $callerName,
                callerRole: $callerRole,
                orderReference: $reference,
                ringingUntil: $call->ringing_until->toIso8601String(),
            ));

            return $call;
        });
    }

    /**
     * Under way (a driver assigned and working it), or delivered or
     * cancelled no more than the window ago. A delivery taken from this
     * driver (reassigned) is never callable: that driver is no longer part
     * of the order.
     */
    private function assertWithinWindow(Delivery $delivery): void
    {
        $until = $this->openUntil($delivery);

        if ($until !== null && $until->greaterThanOrEqualTo(now())) {
            return;
        }

        throw self::refused($delivery->stageValue() === DeliveryStage::Reassigned ? 'not_party' : 'window_closed');
    }

    /**
     * Until when calls on this delivery are let through: while the driver is
     * working it, the earliest the window could close (now plus the window);
     * after delivery or cancellation, that moment plus the window. Null for
     * any other stage (an offer, a delivery taken from its driver) and for
     * an end with no time recorded.
     */
    private function openUntil(Delivery $delivery): ?CarbonImmutable
    {
        $stage = $delivery->stageValue();
        $window = (int) config('calls.window_minutes_after', 30);

        if (in_array($stage, self::WORKING, true)) {
            return now()->toImmutable()->addMinutes($window);
        }

        $endedAt = match ($stage) {
            DeliveryStage::Delivered => $delivery->getAttribute('delivered_at'),
            DeliveryStage::Cancelled => $delivery->getAttribute('cancelled_at'),
            default => null,
        };

        return $endedAt instanceof Carbon ? CarbonImmutable::instance($endedAt)->addMinutes($window) : null;
    }

    /**
     * The delivery a customer's call goes to: the order's latest one that
     * had a driver.
     *
     * @return Builder<Delivery>
     */
    private static function callableDelivery(): Builder
    {
        return Delivery::query()->whereNotNull('driver_id')->orderByDesc('id');
    }

    /**
     * Until when this order's customer may call its driver (DriverCallWindow):
     * the delivery startAsCustomer would call, the rule assertWithinWindow
     * checks, and the switch the route sits behind.
     */
    public function customerMayCallUntil(int $orderId): ?CarbonImmutable
    {
        $delivery = self::callableDelivery()->where('order_id', $orderId)->first();
        $until = $delivery === null ? null : $this->openUntil($delivery);

        if ($delivery === null || $until === null) {
            return null;
        }

        // The route answers "not found" while the switch is off for this
        // person, so there is no call to offer either.
        $customer = $delivery->order()->with('customer')->first()?->getRelationValue('customer');
        $userId = $customer instanceof Model ? $customer->getAttribute('user_id') : null;
        $user = $userId === null ? null : User::query()->find($userId);

        return $this->flags->active(self::FEATURE, $user instanceof User ? $user : null) ? $until : null;
    }

    // ------------------------------------------------------------ answering --

    /**
     * A call this account is part of, with its side ('customer' or
     * 'driver'). Anyone else's call is "not found".
     *
     * @return array{0: CallSession, 1: string}
     */
    public function find(User $user, string $callPublicId): array
    {
        $call = CallSession::query()->where('public_id', $callPublicId)->first();
        $role = $call?->roleOf((int) $user->getKey());

        if ($call === null || $role === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return [$this->settle($call), $role];
    }

    /** The call ringing for this account, or the one it is in; null when none. */
    public function current(User $user): ?CallSession
    {
        $this->expireStale();
        $id = (int) $user->getKey();

        return CallSession::query()
            ->whereIn('status', CallSession::LIVE)
            ->where(fn (Builder $q) => $q->where('caller_user_id', $id)->orWhere('callee_user_id', $id))
            ->orderByDesc('id')
            ->first();
    }

    public function accept(CallSession $call, string $role, User $user): CallSession
    {
        return $this->change($call, function (CallSession $call) use ($role, $user): void {
            if ($role === $call->callerRole()) {
                throw self::refused('not_callee');
            }
            if ($call->status() === CallSession::ACTIVE) {
                return; // answered twice (two taps, a retried request)
            }
            if ($call->status() !== CallSession::RINGING) {
                throw self::refused('not_ringing', ['status' => $call->status()]);
            }

            $call->forceFill(['status' => CallSession::ACTIVE, 'answered_at' => now()])->save();
            $this->audit->record('call.answered', $call, $user);

            $this->events->publish('call.accepted', ['call_id' => $call->public_id], [$this->audience($call, $call->callerRole())]);
            // The callee's other phones stop ringing.
            $this->stopped($call);
        });
    }

    public function decline(CallSession $call, string $role, User $user): CallSession
    {
        return $this->change($call, function (CallSession $call) use ($role, $user): void {
            if ($role === $call->callerRole()) {
                throw self::refused('not_callee');
            }
            if (! $call->isLive()) {
                return;
            }
            if ($call->status() !== CallSession::RINGING) {
                throw self::refused('not_ringing', ['status' => $call->status()]);
            }

            $this->finish($call, CallSession::DECLINED, $role, 'declined', $user);
        });
    }

    /**
     * Hang up. Before an answer, the caller's hang-up cancels the call and
     * the callee's declines it; after, it ends it and its length is kept.
     * Ending a call that is already over changes nothing.
     */
    public function end(CallSession $call, string $role, User $user, string $reason = 'hangup'): CallSession
    {
        $reason = in_array($reason, self::END_REASONS, true) ? $reason : 'hangup';

        return $this->change($call, function (CallSession $call) use ($role, $user, $reason): void {
            if (! $call->isLive()) {
                return;
            }

            if ($call->status() === CallSession::RINGING) {
                $role === $call->callerRole()
                    ? $this->finish($call, $reason === 'hangup' ? CallSession::CANCELLED : CallSession::FAILED, $role, $reason === 'hangup' ? 'cancelled' : $reason, $user)
                    : $this->finish($call, CallSession::DECLINED, $role, 'declined', $user);

                return;
            }

            $this->finish($call, $reason === 'hangup' ? CallSession::ENDED : CallSession::FAILED, $role, $reason, $user);
        });
    }

    // ------------------------------------------------------------- signals --

    /**
     * The technical messages one side sends the other.
     *
     * @param  list<array{kind: string, payload: string}>  $signals
     */
    public function send(CallSession $call, string $role, array $signals): int
    {
        return DB::transaction(function () use ($call, $role, $signals): int {
            /** @var CallSession $call */
            $call = CallSession::query()->whereKey($call->getKey())->lockForUpdate()->firstOrFail();

            if (! $call->isLive()) {
                throw self::refused('ended', ['status' => $call->status()]);
            }

            $limit = (int) config('calls.signals_per_call', 300);
            if (CallSignal::query()->where('call_session_id', $call->getKey())->count() + count($signals) > $limit) {
                throw self::refused('too_many_signals');
            }

            $now = now();
            $last = 0;
            foreach ($signals as $signal) {
                $last = (int) CallSignal::query()->insertGetId([
                    'call_session_id' => $call->getKey(),
                    'sender_role' => $role,
                    'kind' => $signal['kind'],
                    'payload' => $signal['payload'],
                    'created_at' => $now,
                ]);
            }

            // Socket only: the other side reads the messages from here.
            $this->events->nudge('call.signal', ['call_id' => $call->public_id], [$this->audience($call, CallSession::otherRole($role))]);

            return $last;
        });
    }

    /**
     * What the other side sent after the given message id.
     *
     * @return Collection<int, CallSignal>
     */
    public function received(CallSession $call, string $role, int $after): Collection
    {
        return CallSignal::query()
            ->where('call_session_id', $call->getKey())
            ->where('sender_role', CallSession::otherRole($role))
            ->where('id', '>', $after)
            ->orderBy('id')
            ->limit(100)
            ->get();
    }

    // ------------------------------------------------------------- tidying --

    /**
     * Close what nobody closed: calls that rang out unanswered, calls past
     * the longest allowed, and leftover technical messages. Run every minute
     * (calls:expire) and before anything that needs a true picture.
     *
     * @return int how many calls were closed
     */
    public function expireStale(): int
    {
        $closed = 0;
        $tooLong = now()->subMinutes(max(1, (int) config('calls.max_minutes', 60)));

        $stale = CallSession::query()
            ->where(fn (Builder $q) => $q->where(fn (Builder $r) => $r->where('status', CallSession::RINGING)->where('ringing_until', '<', now()))
                ->orWhere(fn (Builder $a) => $a->where('status', CallSession::ACTIVE)->where('answered_at', '<', $tooLong)))
            ->limit(200)
            ->pluck('id');

        foreach ($stale as $id) {
            DB::transaction(function () use ($id, &$closed): void {
                $call = CallSession::query()->whereKey($id)->lockForUpdate()->first();
                if ($call === null || ! $this->settleLocked($call)) {
                    return;
                }
                $closed++;
            });
        }

        // Leftovers of calls ended in a way that skipped the clean-up.
        CallSignal::query()->where('created_at', '<', now()->subHours(2))->delete();

        return $closed;
    }

    /** The call as it stands now, closing it first if it rang out or ran too long. */
    private function settle(CallSession $call): CallSession
    {
        if (! $call->isLive()) {
            return $call;
        }

        return DB::transaction(function () use ($call): CallSession {
            /** @var CallSession $locked */
            $locked = CallSession::query()->whereKey($call->getKey())->lockForUpdate()->firstOrFail();
            $this->settleLocked($locked);

            return $locked;
        });
    }

    /** True when it closed the (locked) call. */
    private function settleLocked(CallSession $call): bool
    {
        if ($call->status() === CallSession::RINGING && $call->ringing_until->isPast()) {
            $this->finish($call, CallSession::MISSED, 'system', 'no_answer', null);

            return true;
        }

        $tooLong = now()->subMinutes(max(1, (int) config('calls.max_minutes', 60)));
        if ($call->status() === CallSession::ACTIVE && $call->answered_at?->lessThan($tooLong)) {
            $this->finish($call, CallSession::ENDED, 'system', 'timeout', null);

            return true;
        }

        return false;
    }

    /**
     * @param  callable(CallSession): void  $change
     */
    private function change(CallSession $call, callable $change): CallSession
    {
        return DB::transaction(function () use ($call, $change): CallSession {
            /** @var CallSession $locked */
            $locked = CallSession::query()->whereKey($call->getKey())->lockForUpdate()->firstOrFail();
            $this->settleLocked($locked);
            $change($locked);

            return $locked;
        });
    }

    /** Close a (locked) call, tell both sides, keep the record, forget the signals. */
    private function finish(CallSession $call, string $status, string $by, string $reason, ?User $actor): void
    {
        $wasRinging = $call->status() === CallSession::RINGING;
        $now = now();
        $answered = $call->answered_at;

        $call->forceFill([
            'status' => $status,
            'ended_at' => $now,
            'ended_by' => $by,
            'end_reason' => $reason,
            'duration_seconds' => $answered === null ? null : max(0, (int) $answered->diffInSeconds($now, true)),
        ])->save();

        CallSignal::query()->where('call_session_id', $call->getKey())->delete();

        $this->audit->record('call.'.$status, $call, $actor, after: array_filter([
            'by' => $by,
            'reason' => $reason,
            'duration_seconds' => $call->getAttribute('duration_seconds'),
        ], fn ($v): bool => $v !== null));

        $this->events->publish('call.ended', [
            'call_id' => $call->public_id,
            'status' => $status,
            'reason' => $reason,
        ], [$this->audience($call, 'customer'), $this->audience($call, 'driver')]);

        if ($wasRinging) {
            $this->stopped($call);
        }
    }

    /** The callee's phones take their incoming-call screen down. */
    private function stopped(CallSession $call): void
    {
        event(new CallStopped(
            calleeUserId: (int) $call->getAttribute('callee_user_id'),
            app: CallSession::otherRole($call->callerRole()),
            callId: (string) $call->public_id,
            status: $call->status(),
        ));
    }

    /**
     * The realtime audience of one side: the customer's or the driver's own
     * channel, which only that account may join.
     *
     * @return array{0: string, 1: int}
     */
    private function audience(CallSession $call, string $role): array
    {
        if ($role === 'driver') {
            return ['driver', (int) $call->getAttribute('driver_id')];
        }

        $customerId = (int) $call->delivery()->first()?->order()->value('customer_id');

        return ['customer', $customerId];
    }

    /** The first word of a name: all the other side is ever shown. */
    public static function firstName(string $name): string
    {
        $name = trim($name);

        return $name === '' ? '' : (string) strtok($name, " \t");
    }

    /** @param  array<string, mixed>  $details */
    private static function refused(string $reason, array $details = []): DomainException
    {
        $messages = [
            'busy' => __('One of you is already in a call. Try again in a moment.'),
            'window_closed' => __('Calls are possible during the delivery and up to 30 minutes after it.'),
            'no_driver' => __('There is no driver to call yet.'),
        ];

        return DomainException::of(ErrorCode::CallNotAllowed, ['reason' => $reason] + $details, $messages[$reason] ?? null);
    }
}
