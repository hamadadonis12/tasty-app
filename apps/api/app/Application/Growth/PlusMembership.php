<?php

declare(strict_types=1);

namespace App\Application\Growth;

use App\Application\Audit\AuditLogger;
use App\Application\Realtime\EventBus;
use App\Domain\Customers\PlusCharges;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Events\PlusPaymentFailed;
use App\Events\PlusPaymentSucceeded;
use App\Models\Customer;
use App\Models\PlusPlan;
use App\Models\PlusSubscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A customer's TastyLife Plus membership, from joining to its end
 * (docs/ops/tastylife-plus.md).
 *
 * - Paid: the customer joins from the app, the phone is charged through the
 *   payments module (PlusCharges), and the membership starts when the
 *   provider confirms the money (PlusPaymentSucceeded). Until a provider is
 *   connected and an administrator turns payments on (PlusSettings), joining
 *   is refused with "coming soon".
 * - Trial or gift: an administrator gives it, with an end date.
 * - Each period ends at ends_at. A paid membership asks for the next
 *   payment then and stays on for the grace days while it waits; a
 *   cancelled one, a trial and a gift end (run(), every few minutes).
 * - Members are reminded before the end, with the customer's "Order
 *   updates" switch deciding whether that reaches their phone.
 *
 * One live membership per customer (a partial unique index): a second join
 * or gift is refused rather than doubled.
 */
final class PlusMembership
{
    public function __construct(
        private readonly PlusSettings $settings,
        private readonly PlusCharges $charges,
        private readonly AuditLogger $audit,
        private readonly EventBus $events,
    ) {}

    /** The membership giving benefits now, or null. */
    public function current(int $customerId, ?Carbon $at = null): ?PlusSubscription
    {
        $at ??= Carbon::now();
        $sub = PlusSubscription::query()
            ->where('customer_id', $customerId)
            ->where('status', PlusSubscription::ACTIVE)
            ->where('starts_at', '<=', $at)
            ->latest('id')
            ->first();

        return $sub !== null && $this->isLive($sub, $at) ? $sub : null;
    }

    /** A membership waiting for its first payment, or null. */
    public function pending(int $customerId): ?PlusSubscription
    {
        return PlusSubscription::query()
            ->where('customer_id', $customerId)
            ->where('status', PlusSubscription::PENDING_PAYMENT)
            ->latest('id')
            ->first();
    }

    /**
     * Running at this moment: inside its period, or a paid one waiting for
     * its renewal within the grace days.
     */
    public function isLive(PlusSubscription $sub, ?Carbon $at = null): bool
    {
        $at ??= Carbon::now();
        if ($sub->status !== PlusSubscription::ACTIVE || $sub->ends_at === null) {
            return false;
        }

        if ($sub->ends_at->gt($at)) {
            return true;
        }

        return $sub->source === PlusSubscription::PAID
            && ! $sub->cancel_at_period_end
            && $sub->renewal_requested_at !== null
            && $sub->ends_at->copy()->addDays($this->settings->all()['renewal_grace_days'])->gt($at);
    }

    /** Whether customers can pay for Plus now. */
    public function canPay(): bool
    {
        return $this->settings->all()['payments_enabled'] && $this->charges->available();
    }

    /**
     * Join and pay. Refused with "coming soon" while paying is off.
     */
    public function join(Customer $customer, PlusPlan $plan, PaymentMethod $method, string $payerPhone): PlusSubscription
    {
        if (! $this->canPay()) {
            throw DomainException::of(ErrorCode::PaymentNotPossible, ['hint' => 'plus_coming_soon'], __('Paying for TastyLife Plus is coming soon.'));
        }

        if (! $plan->active) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $sub = DB::transaction(function () use ($customer, $plan, $method): PlusSubscription {
            DB::table('customers')->where('id', $customer->id)->lockForUpdate()->first();

            $live = PlusSubscription::query()->where('customer_id', $customer->id)
                ->whereIn('status', [PlusSubscription::PENDING_PAYMENT, PlusSubscription::ACTIVE])->first();

            // A second tap while the first payment waits on the phone is
            // the same request.
            if ($live?->status === PlusSubscription::PENDING_PAYMENT && $live->plus_plan_id === $plan->id) {
                return $live;
            }

            if ($live !== null) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'plan_id' => [__('You are already a TastyLife Plus member.')],
                ]);
            }

            return PlusSubscription::query()->create([
                'customer_id' => $customer->id,
                'plus_plan_id' => $plan->id,
                'status' => PlusSubscription::PENDING_PAYMENT,
                'source' => PlusSubscription::PAID,
                'price_minor' => $plan->price_minor,
                'currency' => $plan->currency,
                'payment_method' => $method->value,
            ]);
        });

        if ($sub->wasRecentlyCreated) {
            $this->charge($sub, $payerPhone);
        }

        return $sub->fresh() ?? $sub;
    }

    /**
     * Whether this customer may start the free trial from the app: it is
     * switched on, and they never had Plus in any form.
     */
    public function trialAvailable(int $customerId): bool
    {
        return $this->settings->all()['trial_days'] > 0
            && ! PlusSubscription::query()->where('customer_id', $customerId)->exists();
    }

    /**
     * A new customer starts the free trial from the app, once: Plus for the
     * days an administrator set, nothing to pay, nothing renewed after.
     * Audited.
     */
    public function startTrial(Customer $customer, PlusPlan $plan): PlusSubscription
    {
        $days = $this->settings->all()['trial_days'];
        if ($days <= 0 || ! $plan->active) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        try {
            return DB::transaction(function () use ($customer, $plan, $days): PlusSubscription {
                DB::table('customers')->where('id', $customer->id)->lockForUpdate()->first();

                if (PlusSubscription::query()->where('customer_id', $customer->id)->exists()) {
                    throw DomainException::of(ErrorCode::ValidationFailed, [
                        'plan_id' => [__('The free trial is for customers who never had TastyLife Plus.')],
                    ]);
                }

                $endsAt = CarbonImmutable::now()->addDays($days);
                $sub = PlusSubscription::query()->create([
                    'customer_id' => $customer->id,
                    'plus_plan_id' => $plan->id,
                    'status' => PlusSubscription::ACTIVE,
                    'source' => PlusSubscription::TRIAL,
                    'starts_at' => now(),
                    'ends_at' => $endsAt,
                    'price_minor' => 0,
                    'currency' => $plan->currency,
                    'note' => 'Free trial started in the app',
                ]);

                $this->audit->record('plus.trial_started', $sub, null, null, null, [
                    'customer' => $customer->public_id, 'plan' => $plan->code, 'days' => $days, 'ends_at' => $endsAt->toIso8601String(),
                ]);

                $this->tell($customer, [
                    EventBus::translatable('Welcome to TastyLife Plus'),
                    EventBus::translatable('Your TastyLife Plus is on until :date. Enjoy free delivery and extra points.'),
                ], ['date' => $endsAt->setTimezone('Africa/Kinshasa')->format('d/m/Y')], $sub);

                return $sub;
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505') {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'plan_id' => [__('You are already a TastyLife Plus member.')],
                ]);
            }

            throw $e;
        }
    }

    /**
     * An administrator gives Plus: a trial or a gift, until a date. Audited.
     */
    public function grant(Customer $customer, PlusPlan $plan, string $source, CarbonImmutable $endsAt, User $actor, ?string $note): PlusSubscription
    {
        if (! in_array($source, [PlusSubscription::TRIAL, PlusSubscription::GIFT], true)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['source' => [__('Choose a trial or a gift.')]]);
        }

        if ($endsAt->lessThanOrEqualTo(CarbonImmutable::now())) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['ends_at' => [__('The end date must be in the future.')]]);
        }

        try {
            return DB::transaction(function () use ($customer, $plan, $source, $endsAt, $actor, $note): PlusSubscription {
                DB::table('customers')->where('id', $customer->id)->lockForUpdate()->first();

                if (PlusSubscription::query()->where('customer_id', $customer->id)
                    ->whereIn('status', [PlusSubscription::PENDING_PAYMENT, PlusSubscription::ACTIVE])->exists()) {
                    throw DomainException::of(ErrorCode::ValidationFailed, [
                        'customer_id' => [__('This customer already has TastyLife Plus. Extend it instead.')],
                    ]);
                }

                $sub = PlusSubscription::query()->create([
                    'customer_id' => $customer->id,
                    'plus_plan_id' => $plan->id,
                    'status' => PlusSubscription::ACTIVE,
                    'source' => $source,
                    'starts_at' => now(),
                    'ends_at' => $endsAt,
                    'price_minor' => 0,
                    'currency' => $plan->currency,
                    'granted_by' => $actor->id,
                    'note' => $note === null ? null : mb_substr($note, 0, 255),
                ]);

                $this->audit->record('plus.granted', $sub, $actor, $note, null, [
                    'customer' => $customer->public_id, 'plan' => $plan->code, 'source' => $source, 'ends_at' => $endsAt->toIso8601String(),
                ]);

                $this->tell($customer, [
                    EventBus::translatable('Welcome to TastyLife Plus'),
                    EventBus::translatable('Your TastyLife Plus is on until :date. Enjoy free delivery and extra points.'),
                ], ['date' => $endsAt->setTimezone('Africa/Kinshasa')->format('d/m/Y')], $sub);

                return $sub;
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505') {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'customer_id' => [__('This customer already has TastyLife Plus. Extend it instead.')],
                ]);
            }

            throw $e;
        }
    }

    /** An administrator moves the end date later. Audited. */
    public function extend(PlusSubscription $sub, CarbonImmutable $endsAt, User $actor, ?string $note): PlusSubscription
    {
        return DB::transaction(function () use ($sub, $endsAt, $actor, $note): PlusSubscription {
            $sub = PlusSubscription::query()->whereKey($sub->id)->lockForUpdate()->firstOrFail();

            if ($sub->status !== PlusSubscription::ACTIVE) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['ends_at' => [__('Only a running membership can be extended.')]]);
            }

            if ($sub->ends_at !== null && $endsAt->lessThanOrEqualTo(CarbonImmutable::instance($sub->ends_at))) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['ends_at' => [__('Choose a date after the current end date.')]]);
            }

            $before = ['ends_at' => $sub->ends_at?->toIso8601String()];
            $sub->forceFill(['ends_at' => $endsAt, 'reminded_at' => null, 'renewal_requested_at' => null])->save();
            $this->audit->record('plus.extended', $sub, $actor, $note, $before, ['ends_at' => $endsAt->toIso8601String()]);

            return $sub;
        });
    }

    /**
     * Cancel. The customer's own cancel keeps the benefits until the end of
     * the period they paid for, and nothing more is charged; an
     * administrator may also end it at once. Audited either way.
     */
    public function cancel(PlusSubscription $sub, ?User $actor, bool $immediately = false, ?string $reason = null): PlusSubscription
    {
        return DB::transaction(function () use ($sub, $actor, $immediately, $reason): PlusSubscription {
            $sub = PlusSubscription::query()->whereKey($sub->id)->lockForUpdate()->firstOrFail();

            if ($sub->status === PlusSubscription::PENDING_PAYMENT) {
                $sub->forceFill(['status' => PlusSubscription::FAILED, 'ended_at' => now(), 'end_reason' => 'cancelled_before_payment', 'cancelled_at' => now()])->save();
            } elseif ($sub->status !== PlusSubscription::ACTIVE) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['subscription' => [__('This membership has already ended.')]]);
            } elseif ($immediately) {
                $sub->forceFill([
                    'status' => PlusSubscription::EXPIRED,
                    'cancel_at_period_end' => true,
                    'cancelled_at' => now(),
                    'ended_at' => now(),
                    'end_reason' => 'cancelled_by_admin',
                ])->save();
            } else {
                $sub->forceFill(['cancel_at_period_end' => true, 'cancelled_at' => now()])->save();
            }

            $this->audit->record($immediately ? 'plus.ended' : 'plus.cancelled', $sub, $actor, $reason, null, [
                'ends_at' => $sub->ends_at?->toIso8601String(),
                'by' => $actor === null || $actor->id === $this->userIdOf($sub) ? 'customer' : 'administrator',
            ]);

            return $sub;
        });
    }

    /** The provider confirmed a membership payment: it starts, or renews. */
    public function onPaymentSucceeded(PlusPaymentSucceeded $event): void
    {
        $sub = PlusSubscription::query()->whereKey($event->subscriptionId)->lockForUpdate()->first();
        if ($sub === null) {
            return;
        }

        $days = (int) PlusPlan::query()->whereKey($sub->plus_plan_id)->value('period_days');
        $now = CarbonImmutable::now();

        if ($sub->status === PlusSubscription::ACTIVE && $sub->ends_at !== null) {
            // A renewal: the next period follows the last, with no gap.
            $from = CarbonImmutable::instance($sub->ends_at)->max($now);
            $sub->forceFill(['ends_at' => $from->addDays($days), 'renewal_requested_at' => null, 'reminded_at' => null])->save();

            return;
        }

        /*
         * A first payment, or money that arrived after the request had
         * lapsed: the customer paid, so they get what they paid for -
         * unless another membership started meanwhile, when operations is
         * told to give the money back.
         */
        $other = PlusSubscription::query()->where('customer_id', $sub->customer_id)->whereKeyNot($sub->id)
            ->whereIn('status', [PlusSubscription::PENDING_PAYMENT, PlusSubscription::ACTIVE])->exists();
        if ($other) {
            Log::critical('A Plus payment arrived for a customer who already has a membership. Refund it by hand.', ['subscription' => $sub->public_id]);

            return;
        }

        $sub->forceFill([
            'status' => PlusSubscription::ACTIVE,
            'starts_at' => $now,
            'ends_at' => $now->addDays($days),
            'ended_at' => null,
            'end_reason' => null,
        ])->save();

        $customer = Customer::query()->find($sub->customer_id);
        if ($customer !== null) {
            $this->tell($customer, [
                EventBus::translatable('Welcome to TastyLife Plus'),
                EventBus::translatable('Your TastyLife Plus is on until :date. Enjoy free delivery and extra points.'),
            ], ['date' => $now->addDays($days)->setTimezone('Africa/Kinshasa')->format('d/m/Y')], $sub);
        }
    }

    /** A membership payment failed: a first one ends the request. */
    public function onPaymentFailed(PlusPaymentFailed $event): void
    {
        $sub = PlusSubscription::query()->whereKey($event->subscriptionId)->lockForUpdate()->first();

        if ($sub?->status === PlusSubscription::PENDING_PAYMENT) {
            $sub->forceFill(['status' => PlusSubscription::FAILED, 'ended_at' => now(), 'end_reason' => 'payment_failed'])->save();
        }
    }

    /**
     * The timed work (plus:run): lapsed payment requests, reminders,
     * renewals and ends. Returns how many memberships it changed.
     */
    public function run(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $settings = $this->settings->all();
        $changed = 0;

        // A first payment nobody approved.
        $changed += PlusSubscription::query()
            ->where('status', PlusSubscription::PENDING_PAYMENT)
            ->where('created_at', '<', $now->subMinutes($settings['payment_wait_minutes']))
            ->update(['status' => PlusSubscription::FAILED, 'ended_at' => $now, 'end_reason' => 'payment_not_received', 'updated_at' => $now]);

        // Reminders, once a period.
        if ($settings['reminder_days'] > 0) {
            PlusSubscription::query()
                ->where('status', PlusSubscription::ACTIVE)
                ->whereNull('reminded_at')
                ->where('ends_at', '>', $now)
                ->where('ends_at', '<=', $now->addDays($settings['reminder_days']))
                // By id, not by page: each row changes as it is handled,
                // and paging by offset would then skip rows.
                ->lazyById(200)
                ->each(function (PlusSubscription $sub): void {
                    $this->remind($sub);
                });
        }

        // Periods that are over.
        PlusSubscription::query()
            ->where('status', PlusSubscription::ACTIVE)
            ->where('ends_at', '<=', $now)
            ->lazyById(200)
            ->each(function (PlusSubscription $sub) use ($now, $settings, &$changed): void {
                $renews = $sub->source === PlusSubscription::PAID && ! $sub->cancel_at_period_end && $this->canPay();

                if ($renews && $sub->renewal_requested_at === null) {
                    $this->askForRenewal($sub);
                    $changed++;

                    return;
                }

                if ($renews && $sub->ends_at !== null && CarbonImmutable::instance($sub->ends_at)->addDays($settings['renewal_grace_days'])->greaterThan($now)) {
                    return;
                }

                $this->end($sub, match (true) {
                    $sub->source === PlusSubscription::TRIAL => 'trial_ended',
                    $sub->source === PlusSubscription::GIFT => 'gift_ended',
                    $sub->cancel_at_period_end => 'cancelled',
                    $renews => 'renewal_not_paid',
                    default => 'period_ended',
                });
                $changed++;
            });

        return $changed;
    }

    private function end(PlusSubscription $sub, string $reason): void
    {
        DB::transaction(function () use ($sub, $reason): void {
            $locked = PlusSubscription::query()->whereKey($sub->id)->lockForUpdate()->first();
            if ($locked?->status !== PlusSubscription::ACTIVE) {
                return;
            }

            $locked->forceFill(['status' => PlusSubscription::EXPIRED, 'ended_at' => now(), 'end_reason' => $reason])->save();
            $customer = Customer::query()->find($locked->customer_id);
            if ($customer !== null) {
                $this->tell($customer, [
                    EventBus::translatable('Your TastyLife Plus has ended'),
                    EventBus::translatable('Free delivery and extra points have stopped. You can join again from the Points tab.'),
                ], [], $locked);
            }
        });
    }

    private function remind(PlusSubscription $sub): void
    {
        $customer = Customer::query()->find($sub->customer_id);
        $date = $sub->ends_at?->copy()->setTimezone('Africa/Kinshasa')->format('d/m/Y') ?? '';
        $renews = $sub->source === PlusSubscription::PAID && ! $sub->cancel_at_period_end && $this->canPay();

        if ($customer !== null) {
            $this->tell($customer, $renews ? [
                EventBus::translatable('TastyLife Plus renews soon'),
                EventBus::translatable('Your TastyLife Plus renews on :date. You will be asked to approve the payment on your phone.'),
            ] : [
                EventBus::translatable('TastyLife Plus ends soon'),
                EventBus::translatable('Your TastyLife Plus ends on :date.'),
            ], ['date' => $date], $sub);
        }

        $sub->forceFill(['reminded_at' => now()])->save();
    }

    private function askForRenewal(PlusSubscription $sub): void
    {
        $sub->forceFill(['renewal_requested_at' => now()])->save();
        $customer = Customer::query()->find($sub->customer_id);
        $phone = $customer === null ? '' : (string) $customer->getAttribute('phone');

        if ($phone === '' || $sub->payment_method === null) {
            return;
        }

        $plan = PlusPlan::query()->find($sub->plus_plan_id);
        // The renewal is at today's price of the plan.
        $sub->forceFill(['price_minor' => $plan->price_minor ?? $sub->price_minor])->save();

        // A provider that cannot be reached now does not stop the other
        // memberships: this one stays on through its grace days and is
        // ended then if nothing was paid.
        try {
            $this->charge($sub, $phone);
        } catch (Throwable $e) {
            Log::warning('A TastyLife Plus renewal could not be asked for.', ['subscription' => $sub->public_id, 'error' => $e->getMessage()]);
        }
    }

    private function charge(PlusSubscription $sub, string $payerPhone): void
    {
        try {
            $result = $this->charges->charge(
                (int) $sub->id,
                (int) $sub->customer_id,
                (int) $sub->price_minor,
                (string) $sub->currency,
                (string) $sub->payment_method,
                $payerPhone,
            );
        } catch (Throwable $e) {
            if ($sub->status === PlusSubscription::PENDING_PAYMENT) {
                $sub->forceFill(['status' => PlusSubscription::FAILED, 'ended_at' => now(), 'end_reason' => 'payment_not_started'])->save();
            }

            throw $e;
        }

        if ($result['status'] === 'failed' && $sub->status === PlusSubscription::PENDING_PAYMENT) {
            $sub->forceFill(['status' => PlusSubscription::FAILED, 'ended_at' => now(), 'end_reason' => 'payment_failed'])->save();
        }
    }

    /**
     * A message about the membership: in the inbox and on the phone, unless
     * the customer turned "Order updates" off - the switch for messages about
     * what they bought, never "Offers and news". Nothing is sent then; the
     * Plus page shows the dates.
     *
     * @param  array{0: string, 1: string}  $message
     * @param  array<string, string>  $replace
     */
    private function tell(Customer $customer, array $message, array $replace, PlusSubscription $sub): void
    {
        $userId = $customer->getAttribute('user_id');
        if ($userId === null || $customer->getAttribute('notify_order_updates') === false) {
            return;
        }

        $this->events->notify((int) $userId, 'customer', $message, $replace, ['type' => 'plus.changed', 'subscription_id' => $sub->public_id]);
    }

    private function userIdOf(PlusSubscription $sub): ?int
    {
        $id = Customer::query()->whereKey($sub->customer_id)->value('user_id');

        return $id === null ? null : (int) $id;
    }
}
