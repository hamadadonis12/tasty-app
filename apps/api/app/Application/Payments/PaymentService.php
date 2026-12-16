<?php

declare(strict_types=1);

namespace App\Application\Payments;

use App\Application\Wallet\WalletTopUps;
use App\Application\Audit\AuditLogger;
use App\Application\Events\DomainEvents;
use App\Application\Orders\OrderPayments;
use App\Application\Orders\OrderTips;
use App\Application\Realtime\EventBus;
use App\Application\Risk\PromoLimits;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Disputes\MoneyGivenBack;
use App\Domain\Orders\OrderStatus;
use App\Domain\Payments\PaymentGateway;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Events\PaymentFailed;
use App\Events\PlusPaymentFailed;
use App\Events\PlusPaymentSucceeded;
use App\Jobs\RefundPayment;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Taking payment for an order by mobile money.
 *
 * Nothing writes payments.status except this class, and every move is
 * checked against PaymentStatus::allowedNext and recorded in payment_events in
 * the same transaction. The only way to reach `succeeded` is a provider
 * callback the gateway has authenticated.
 *
 * The provider is called outside any transaction. A slow network call
 * holding a row lock would block every other request for that order, and if
 * the call fails after the payment row was written, the row is moved to
 * failed rather than left pending for ever.
 *
 * One payment request per order (tracker RM-21): a partial unique index
 * allows one live payment per order, a second tap returns the payment that
 * is already waiting, and the route requires an Idempotency-Key. A cancelled
 * order that was paid gets exactly one refund through the gateway.
 */
final class PaymentService
{
    /** A refund the provider could not be asked for, still being tried again. */
    public const REFUND_RETRYING = 'provider_error_retrying';

    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly EventBus $events,
        private readonly DomainEvents $domainEvents,
    ) {}

    /**
     * Ask the provider to charge the customer's phone for an order.
     *
     * $method may be left out: an order paid by mobile money is charged on
     * the network chosen at checkout (tracker CA-14), and a different one is
     * refused rather than quietly used. A cash order is refused (review F2).
     */
    public function start(Order $order, Customer $customer, ?PaymentMethod $method, string $payerPhone): Payment
    {
        $payer = PhoneNumber::parse($payerPhone);
        $chosen = $order->paymentMethod()->mobileMoney();

        /*
         * Only an order placed to be paid by mobile money is paid here
         * (review F2). A cash order used to accept any network at any time,
         * even at the door: while that payment was pending the driver was
         * told there was nothing to collect, and the handover recorded no
         * cash, so a declined PIN left a delivered order nobody paid for.
         */
        if ($chosen === null) {
            throw DomainException::of(ErrorCode::PaymentNotPossible, ['hint' => 'cash_order'], __('This order is paid in cash on delivery.'));
        }

        if ($method !== null && $method !== $chosen) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'method' => [__('This order is paid with :method, as chosen at checkout.', ['method' => $order->paymentMethod()->label()])],
            ]);
        }

        $method ??= $chosen;

        // A promotion on this order limited per mobile-money number (B4).
        app(PromoLimits::class)->paymentStarting((int) $order->id, (int) $customer->id, $payer->e164);

        [$payment, $created] = DB::transaction(function () use ($order, $customer, $method, $payer): array {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            // Checked again on the locked row, should the way to pay ever change.
            if (! $order->paymentMethod()->isPrepaid()) {
                throw DomainException::of(ErrorCode::PaymentNotPossible, ['hint' => 'cash_order'], __('This order is paid in cash on delivery.'));
            }

            // Nothing to pay for once the order is over (audit NF-023).
            if (in_array($order->status, [OrderStatus::Cancelled, OrderStatus::Delivered], true)) {
                throw DomainException::of(ErrorCode::PaymentNotPossible);
            }

            // Points or a code covered all of it, and no tip was chosen:
            // there is nothing to charge.
            if (OrderTips::amountDue($order) <= 0) {
                throw DomainException::of(ErrorCode::PaymentNotPossible, ['hint' => 'nothing_to_pay'], __('There is nothing to pay for this order.'));
            }

            // The time to pay ran out; orders:expire-unpaid cancels it.
            if ($order->isAwaitingPayment() && $order->getAttribute('payment_due_at')?->isPast()) {
                throw DomainException::of(ErrorCode::PaymentNotPossible, ['hint' => 'payment_expired'], __('The time to pay for this order has run out.'));
            }

            $live = Payment::where('order_id', $order->id)
                ->where('purpose', Payment::FOR_ORDER)
                ->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Processing, PaymentStatus::Succeeded])
                ->first();

            if ($live?->status === PaymentStatus::Succeeded) {
                throw DomainException::of(ErrorCode::PaymentAlreadyMade);
            }

            // A second tap while the first is still waiting on the phone is
            // the same payment, not another charge.
            if ($live !== null) {
                return [$live, false];
            }

            $payment = Payment::create([
                'order_id' => $order->id,
                'customer_id' => $customer->id,
                'provider' => $this->gateway->name(),
                'method' => $method,
                'payer_last4' => substr($payer->e164, -4),
                // The order and a tip chosen at checkout, in one payment
                // (tracker #54).
                'amount_centimes' => OrderTips::amountDue($order),
                'purpose' => Payment::FOR_ORDER,
                'currency' => $order->currency ?? 'CDF',
                'status' => PaymentStatus::Pending,
            ]);

            $this->record($payment, null, PaymentStatus::Pending, 'customer');

            return [$payment, true];
        });

        // Only the request that created the payment asks the provider to
        // charge the phone. A second tap arriving while the first is still
        // talking to the provider used to send a second charge prompt, whose
        // reference was then lost (audit: double payment prompt).
        if (! $created) {
            return $payment;
        }

        return $this->ask($payment, $payer);
    }

    /**
     * A tip for the driver, after delivery (tracker #54).
     *
     * The driver has left, so a tip added now is paid by mobile money as a
     * payment of its own (purpose "tip"), on any available network. It is
     * written on the order, and becomes the driver's, only when the provider
     * confirms it. One live tip payment per order: a second tap returns it.
     */
    public function startTip(Order $order, Customer $customer, PaymentMethod $method, string $payerPhone, int $amount): Payment
    {
        $payer = PhoneNumber::parse($payerPhone);

        [$payment, $created] = DB::transaction(function () use ($order, $customer, $method, $payer, $amount): array {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            $live = Payment::where('order_id', $order->id)
                ->where('purpose', Payment::FOR_TIP)
                ->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Processing, PaymentStatus::Succeeded])
                ->first();

            if ($live?->status === PaymentStatus::Succeeded) {
                throw DomainException::of(ErrorCode::TipNotAllowed, ['reason' => 'already_tipped'], __('You already tipped the driver for this order.'));
            }

            if ($live !== null) {
                return [$live, false];
            }

            app(OrderTips::class)->assertCanTipAfterDelivery($order, $amount);

            $payment = Payment::create([
                'order_id' => $order->id,
                'customer_id' => $customer->id,
                'provider' => $this->gateway->name(),
                'method' => $method,
                'payer_last4' => substr($payer->e164, -4),
                'amount_centimes' => $amount,
                'currency' => $order->currency ?? 'CDF',
                'status' => PaymentStatus::Pending,
                'purpose' => Payment::FOR_TIP,
            ]);

            $this->record($payment, null, PaymentStatus::Pending, 'customer', ['purpose' => Payment::FOR_TIP]);

            return [$payment, true];
        });

        if (! $created) {
            return $payment;
        }

        return $this->ask($payment, $payer);
    }

    /**
     * Money added to the customer's wallet by mobile money (docs/ops/
     * wallet.md). A payment of its own, with no order: the wallet is
     * credited when the provider's signed callback confirms it, never
     * before. The caller (WalletTopUps) checks the switches and limits.
     */
    public function startTopUp(Customer $customer, PaymentMethod $method, string $payerPhone, int $amount, string $currency): Payment
    {
        $payer = PhoneNumber::parse($payerPhone);

        $payment = DB::transaction(function () use ($customer, $method, $payer, $amount, $currency): Payment {
            $payment = Payment::create([
                'order_id' => null,
                'customer_id' => $customer->id,
                'provider' => $this->gateway->name(),
                'method' => $method,
                'payer_last4' => substr($payer->e164, -4),
                'amount_centimes' => $amount,
                'currency' => $currency,
                'status' => PaymentStatus::Pending,
                'purpose' => Payment::FOR_WALLET_TOPUP,
            ]);

            $this->record($payment, null, PaymentStatus::Pending, 'customer', ['purpose' => Payment::FOR_WALLET_TOPUP]);

            return $payment;
        });

        return $this->ask($payment, $payer);
    }

    /**
     * A TastyLife Plus membership (docs/ops/tastylife-plus.md): a payment of
     * its own (purpose "plus"), with no order, through the same gateway and
     * the same rules as an order's. One live payment per membership: a
     * second tap returns it. The membership follows the outcome by event
     * (PlusPaymentSucceeded, PlusPaymentFailed).
     */
    public function startPlus(int $subscriptionId, int $customerId, PaymentMethod $method, string $payerPhone, int $amount, string $currency): Payment
    {
        $payer = PhoneNumber::parse($payerPhone);

        if ($amount <= 0) {
            throw DomainException::of(ErrorCode::PaymentNotPossible, ['hint' => 'nothing_to_pay'], __('There is nothing to pay.'));
        }

        [$payment, $created] = DB::transaction(function () use ($subscriptionId, $customerId, $method, $payer, $amount, $currency): array {
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['plus-payment:'.$subscriptionId]);

            $live = Payment::where('plus_subscription_id', $subscriptionId)
                ->where('purpose', Payment::FOR_PLUS)
                ->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Processing])
                ->first();

            if ($live !== null) {
                return [$live, false];
            }

            $payment = Payment::create([
                'order_id' => null,
                'plus_subscription_id' => $subscriptionId,
                'customer_id' => $customerId,
                'provider' => $this->gateway->name(),
                'method' => $method,
                'payer_last4' => substr($payer->e164, -4),
                'amount_centimes' => $amount,
                'currency' => $currency,
                'status' => PaymentStatus::Pending,
                'purpose' => Payment::FOR_PLUS,
            ]);

            $this->record($payment, null, PaymentStatus::Pending, 'customer', ['purpose' => Payment::FOR_PLUS]);

            return [$payment, true];
        });

        if (! $created) {
            return $payment;
        }

        return $this->ask($payment, $payer);
    }

    /** Ask the provider to charge the phone for a payment just written. */
    private function ask(Payment $payment, PhoneNumber $payer): Payment
    {
        try {
            $result = $this->gateway->initiate($payment, $payer->e164);
        } catch (DomainException $e) {
            $this->move($payment, PaymentStatus::Failed, 'gateway', ['reason' => $e->errorCode->value]);

            throw $e;
        } catch (Throwable $e) {
            Log::warning('Payment could not be started.', ['payment' => $payment->public_id, 'provider' => $this->gateway->name(), 'error' => $e->getMessage()]);
            $this->move($payment, PaymentStatus::Failed, 'gateway', ['reason' => 'provider_error']);

            throw DomainException::of(ErrorCode::ProviderNotConfigured, ['provider' => 'payments'], __('The payment could not be started. Please try again.'));
        }

        return $result['accepted']
            ? $this->move($payment, PaymentStatus::Processing, 'gateway', [], ['provider_reference' => $result['reference']])
            : $this->move($payment, PaymentStatus::Failed, 'gateway', ['reason' => $result['failure_reason']], [
                'provider_reference' => $result['reference'],
                'failure_reason' => $result['failure_reason'],
            ]);
    }

    /**
     * Apply a provider callback.
     *
     * Returns null when the callback is not genuine. Applying the same
     * callback twice changes nothing the second time. A success arriving for
     * a payment that was already cancelled or failed is not applied - it is
     * recorded and logged loudly, because it means money may have moved for
     * a payment the system gave up on, and a person has to reconcile it.
     *
     * @param  array<string, string>  $headers
     */
    public function applyCallback(string $provider, string $rawBody, array $headers): ?Payment
    {
        if ($provider !== $this->gateway->name()) {
            return null;
        }

        $callback = $this->gateway->parseCallback($rawBody, $headers);

        if ($callback === null) {
            return null;
        }

        return DB::transaction(function () use ($provider, $callback): Payment {
            $found = Payment::where('provider', $provider)
                ->where('provider_reference', $callback['reference'])
                ->first(['id', 'order_id']);

            /*
             * The order first, then the payment (docs/architecture/
             * locking.md): a success may release the order to its kitchen,
             * and a cancellation takes the order and then its payments. In
             * the other order the two deadlocked.
             */
            if ($found !== null) {
                Order::query()->whereKey($found->order_id)->lockForUpdate()->first(['id']);
            }

            $payment = $found === null ? null : Payment::query()->whereKey($found->id)->lockForUpdate()->first();

            if ($payment === null) {
                throw DomainException::of(ErrorCode::NotFound);
            }

            if ($payment->events()->where('provider_event_id', $callback['event_id'])->exists()) {
                return $payment;
            }

            // The end of a refund the provider took time over (tracker RM-21).
            if ($callback['outcome'] === 'refunded') {
                return $this->applyRefundCallback($payment, $callback);
            }

            $to = $callback['outcome'] === 'succeeded' ? PaymentStatus::Succeeded : PaymentStatus::Failed;

            /*
             * A success is only a success for the full amount in the right
             * currency (audit NF-024). A partial payment, one in another
             * currency, or a callback that does not say, is never marked
             * paid: the payment fails so the customer can pay again, the
             * money that did move is flagged to be returned, and operations
             * is told. This holds for every gateway, whatever its adapter.
             */
            $mismatch = $to === PaymentStatus::Succeeded ? $this->mismatch($payment, $callback) : null;

            /*
             * A repeat success for a payment already paid in full (or paid and
             * then refunded), whatever amount the repeat reports or leaves out,
             * is the provider sending old news: recorded, and nothing more. The
             * order was paid correctly the first time, so it is never flagged
             * for a refund (tracker NF-152).
             */
            if ($mismatch !== null && in_array($payment->status, [PaymentStatus::Succeeded, PaymentStatus::Refunded], true)) {
                Log::warning('A provider repeated a success that does not match a payment already settled. Recorded only.', [
                    'payment' => $payment->public_id,
                    'provider' => $provider,
                ] + $mismatch);
                $this->record($payment, $payment->status, $payment->status, 'provider', ['ignored_outcome' => 'succeeded'] + $mismatch, $callback['event_id']);

                return $payment;
            }

            if ($mismatch !== null) {
                Log::critical('A provider reported a payment that does not match what was asked. Not marked paid; reconcile by hand.', [
                    'payment' => $payment->public_id,
                    'provider' => $provider,
                ] + $mismatch);

                $payment->forceFill(['refund_required_at' => now()])->save();

                if (! $payment->status->canTransitionTo(PaymentStatus::Failed)) {
                    $this->record($payment, $payment->status, $payment->status, 'provider', ['ignored_outcome' => 'succeeded'] + $mismatch, $callback['event_id']);

                    return $payment;
                }

                return $this->move($payment, PaymentStatus::Failed, 'provider', $mismatch, [
                    'failure_reason' => $mismatch['reason'],
                ], $callback['event_id']);
            }

            if (! $payment->status->canTransitionTo($to)) {
                $this->record($payment, $payment->status, $payment->status, 'provider', [
                    'ignored_outcome' => $to->value,
                    'reason' => $callback['reason'],
                ], $callback['event_id']);

                /*
                 * Money moved for a payment we gave up on (cancelled with its
                 * order, expired by payments:expire-stuck, or failed): it is
                 * owed back, listed for operations (admin payments, filter
                 * late_success), and refunded through the provider once this
                 * commits (review F11).
                 *
                 * A success for a payment that already succeeded (or was
                 * refunded after succeeding), or a repeat of a late success
                 * already handled, is the provider sending the news again
                 * with a new event id: recorded above and nothing more. It
                 * used to flag a correctly paid order "refund required"
                 * (PR #50 review, finding 1).
                 */
                $lateSuccess = $to === PaymentStatus::Succeeded
                    && in_array($payment->status, [PaymentStatus::Cancelled, PaymentStatus::Failed], true)
                    && $payment->late_succeeded_at === null;

                if ($lateSuccess) {
                    Log::critical('A provider reported success for a payment that had already ended. Refunding it.', [
                        'payment' => $payment->public_id,
                        'status' => $payment->status->value,
                        'provider' => $provider,
                    ]);

                    $payment->forceFill(['refund_required_at' => $payment->refund_required_at ?? now(), 'late_succeeded_at' => now()])->save();
                    RefundPayment::dispatch((int) $payment->id);
                }

                return $payment;
            }

            $payment = $this->move($payment, $to, 'provider', ['reason' => $callback['reason']], [
                'failure_reason' => $to === PaymentStatus::Failed ? $callback['reason'] : null,
                'succeeded_at' => $to === PaymentStatus::Succeeded ? now() : null,
            ], $callback['event_id']);

            // Paid: an order held for its payment goes to its restaurant now
            // (tracker RM-21), in the same transaction as the payment. A tip
            // paid after delivery goes on the order, for the driver (#54).
            // A membership starts or renews (TastyLife Plus).
            if ($to === PaymentStatus::Succeeded && $payment->getAttribute('purpose') === Payment::FOR_WALLET_TOPUP) {
                // Money added to the wallet (docs/ops/wallet.md), once.
                app(WalletTopUps::class)->paid($payment);
            } elseif ($payment->getAttribute('purpose') === Payment::FOR_PLUS) {
                event($to === PaymentStatus::Succeeded
                    ? new PlusPaymentSucceeded((int) $payment->getAttribute('plus_subscription_id'), (int) $payment->amount_centimes, (string) $payment->currency)
                    : new PlusPaymentFailed((int) $payment->getAttribute('plus_subscription_id'), $callback['reason']));
            } elseif ($to === PaymentStatus::Succeeded && $payment->getAttribute('purpose') === Payment::FOR_TIP) {
                app(OrderTips::class)->paidAfterDelivery(Order::query()->findOrFail($payment->order_id), (int) $payment->amount_centimes);
            } elseif ($to === PaymentStatus::Succeeded) {
                app(OrderPayments::class)->paid(Order::query()->findOrFail($payment->order_id));
            }

            return $payment;
        });
    }

    /**
     * A provider reports that a refund it accepted earlier is done.
     *
     * Only the full amount, in the payment's currency, completes it; anything
     * else is recorded and left flagged for a person, like a mismatched
     * payment (audit NF-024).
     *
     * @param  array{event_id: string, reference: string, outcome: string, reason: ?string, amount_centimes: ?int, currency: ?string}  $callback
     */
    private function applyRefundCallback(Payment $payment, array $callback): Payment
    {
        $mismatch = $this->mismatch($payment, $callback);

        if ($mismatch !== null || ! $payment->isRefundable()) {
            $this->record($payment, $payment->status, $payment->status, 'provider', [
                'ignored_outcome' => 'refunded',
            ] + ($mismatch ?? ['reason' => 'not_refundable']), $callback['event_id']);

            if ($mismatch !== null) {
                Log::critical('A provider reported a refund that does not match the payment. Reconcile by hand.', [
                    'payment' => $payment->public_id,
                ] + $mismatch);
            }

            return $payment;
        }

        return $this->move($payment, PaymentStatus::Refunded, 'provider', ['reason' => 'refund_completed'], [
            'refunded_at' => now(),
        ], $callback['event_id']);
    }

    /**
     * Why a reported success does not match the payment, or null when it does.
     *
     * @param  array{amount_centimes: ?int, currency: ?string}  $callback
     * @return array{reason: string, expected_amount_centimes: int, reported_amount_centimes: ?int, expected_currency: string, reported_currency: ?string}|null
     */
    private function mismatch(Payment $payment, array $callback): ?array
    {
        $expectedAmount = (int) $payment->amount_centimes;
        $expectedCurrency = strtoupper((string) $payment->currency);
        $amount = $callback['amount_centimes'];
        $currency = $callback['currency'] === null ? null : strtoupper($callback['currency']);

        $reason = match (true) {
            $amount === null || $currency === null => 'amount_not_reported',
            $currency !== $expectedCurrency => 'currency_mismatch',
            $amount !== $expectedAmount => 'amount_mismatch',
            default => null,
        };

        return $reason === null ? null : [
            'reason' => $reason,
            'expected_amount_centimes' => $expectedAmount,
            'reported_amount_centimes' => $amount,
            'expected_currency' => $expectedCurrency,
            'reported_currency' => $currency,
        ];
    }

    /**
     * The order was cancelled: settle what was paid or being paid (audit NF-022).
     *
     * A payment still waiting is cancelled, so a late approval is not
     * applied. A payment that succeeded is flagged as owed back and refunded
     * through the gateway once the cancellation has committed (tracker
     * RM-21). If the provider refuses or none is connected, the flag stays
     * and operations settles it from the flagged list.
     */
    public function orderCancelled(Order $order): void
    {
        $payments = Payment::where('order_id', $order->id)
            ->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Processing, PaymentStatus::Succeeded])
            ->lockForUpdate()
            ->get();

        foreach ($payments as $payment) {
            if ($payment->status === PaymentStatus::Succeeded) {
                if ($payment->refund_required_at === null) {
                    $payment->forceFill(['refund_required_at' => now()])->save();
                    $this->record($payment, PaymentStatus::Succeeded, PaymentStatus::Succeeded, 'system', ['refund_required' => 'order_cancelled']);
                }

                RefundPayment::dispatch((int) $payment->id);

                continue;
            }

            $this->move($payment, PaymentStatus::Cancelled, 'system', ['reason' => 'order_cancelled']);
        }
    }

    /**
     * Support gives a customer their money back for an order (close-out:
     * live support chat). The order's paid payment is flagged as owed back,
     * with who asked and why, and refunded through the gateway after the
     * commit exactly as a cancelled order's would be: once, retried, and
     * left on the flagged list if the provider refuses.
     *
     * Only the whole payment: the providers take no partial refunds. A
     * payment already owed back or refunded is refused (nothing is paid
     * twice). The caller checks the administrator's limit.
     */
    public function refundForSupport(Order $order, int $actorId, string $reason): Payment
    {
        $payment = DB::transaction(function () use ($order, $actorId, $reason): Payment {
            Order::query()->whereKey($order->id)->lockForUpdate()->first(['id']);
            $payment = Payment::query()->where('order_id', $order->id)
                ->where('purpose', Payment::FOR_ORDER)
                ->where('status', PaymentStatus::Succeeded->value)
                ->lockForUpdate()
                ->first();

            if ($payment === null) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['order' => [__('This order has no online payment to give back.')]]);
            }

            if ($payment->refund_required_at !== null || $payment->refunded_at !== null) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['order' => [__('This payment is already being given back.')]]);
            }

            // Nothing given back on the order's reports already (security
            // review): checked again here, under the order's lock, which a
            // report's automatic settlement takes too.
            $already = app(MoneyGivenBack::class)->onOrder((int) $order->id);
            if ($already > 0) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'order' => [__('Part of this order was already made good on a reported problem. Settle the rest on that report, not with a full refund.')],
                    'given_back_minor' => $already,
                ]);
            }

            $payment->forceFill(['refund_required_at' => now()])->save();
            $this->record($payment, PaymentStatus::Succeeded, PaymentStatus::Succeeded, 'admin', [
                'refund_required' => 'support',
                'actor_id' => $actorId,
                'reason' => $reason,
            ]);

            return $payment;
        });

        RefundPayment::dispatch((int) $payment->id);

        return $payment;
    }

    /**
     * Give a succeeded payment's money back, once (tracker RM-21), or one
     * whose success came after it was given up on (review F11).
     *
     * The refund is claimed under the payment's lock before the provider is
     * called, so two runs never both ask; the provider is called outside any
     * transaction, with an idempotency key that is the same for every attempt
     * at this refund. A provider error releases the claim so the queued job
     * can try again; a refusal is recorded and left for operations.
     */
    public function refund(Payment $payment): Payment
    {
        $claimed = DB::transaction(function () use ($payment): ?Payment {
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if (! $payment->isRefundable()
                || $payment->refund_required_at === null
                || $payment->refund_requested_at !== null) {
                return null;
            }

            $payment->forceFill(['refund_requested_at' => now(), 'refund_failure_reason' => null])->save();
            $this->record($payment, $payment->status, $payment->status, 'system', ['refund' => 'requested']);

            return $payment;
        });

        if ($claimed === null) {
            return $payment->fresh() ?? $payment;
        }

        try {
            $result = $this->gateway->refund($claimed, 'refund-'.$claimed->public_id);
        } catch (DomainException $e) {
            // No provider connected: nothing to retry. The payment stays
            // flagged as owed back, for operations.
            $this->refundNotMade($claimed, $e->errorCode->value);

            return $claimed->fresh() ?? $claimed;
        } catch (Throwable $e) {
            Log::warning('A refund could not be asked of the provider; it will be tried again.', [
                'payment' => $claimed->public_id, 'provider' => $this->gateway->name(), 'error' => $e->getMessage(),
            ]);
            // Still being tried again (RefundPayment's backoff): not yet one
            // for operations to settle by hand, or the customer could be paid
            // back twice. refundGaveUp() marks it once the tries run out.
            $this->refundNotMade($claimed, self::REFUND_RETRYING);

            throw $e;
        }

        if ($result['status'] === 'succeeded') {
            return $this->move($claimed, PaymentStatus::Refunded, 'gateway', ['reason' => $claimed->late_succeeded_at !== null ? 'late_success' : 'order_cancelled'], [
                'refund_reference' => $result['reference'],
                'refunded_at' => now(),
            ]);
        }

        // Accepted and still going: the provider's "refunded" callback ends
        // it. Refused: recorded, and the flag stays for operations.
        $refused = $result['status'] !== 'pending';

        if ($refused) {
            Log::error('A provider refused a refund. Settle it by hand.', ['payment' => $claimed->public_id, 'reason' => $result['failure_reason']]);
        }

        return DB::transaction(function () use ($claimed, $result, $refused): Payment {
            $claimed->forceFill([
                'refund_reference' => $result['reference'],
                'refund_failure_reason' => $refused ? ($result['failure_reason'] ?? 'refused') : null,
            ])->save();
            $this->record($claimed, $claimed->status, $claimed->status, 'gateway', [
                'refund' => $refused ? 'refused' : 'pending',
                'reason' => $result['failure_reason'],
            ]);

            return $claimed;
        });
    }

    /**
     * The automatic refund tried for the last time and the provider never
     * answered: now it is operations' to settle by hand (review of PR #50).
     */
    public function refundGaveUp(int $paymentId): void
    {
        DB::transaction(function () use ($paymentId): void {
            $payment = Payment::whereKey($paymentId)->lockForUpdate()->first();

            if ($payment === null
                || $payment->refunded_at !== null
                || $payment->refund_requested_at !== null
                || $payment->getAttribute('refund_failure_reason') !== self::REFUND_RETRYING) {
                return;
            }

            $payment->forceFill(['refund_failure_reason' => 'provider_error'])->save();
            $this->record($payment, $payment->status, $payment->status, 'system', ['refund' => 'gave_up', 'reason' => 'provider_error']);
        });
    }

    /**
     * Operations paid the customer back outside TastyLife - from the
     * provider's dashboard after it refused or never answered (tracker
     * NF-151). Recorded under the payment's lock as requested and made, so
     * the automatic refund, should it run again, does nothing: the customer
     * is never paid back twice. Refused while a refund is with the provider
     * or already made, and for a payment nothing is owed on. A refund the
     * provider refused stays "requested" with its reason, and is final: that
     * one may be marked (review of NF-151), it is the main case for this.
     */
    public function refundedByHand(Payment $payment, User $admin, string $reference, ?string $note): Payment
    {
        return DB::transaction(function () use ($payment, $admin, $reference, $note): Payment {
            // The order first, then the payment (docs/architecture/
            // locking.md), like every other payment move: the other way
            // round deadlocked with a provider callback or a cancellation.
            Order::query()->whereKey($payment->order_id)->lockForUpdate()->first(['id']);
            $locked = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $reason = $locked->getAttribute('refund_failure_reason');

            // Requested and no reason (or still being tried again): the
            // provider may yet pay it, so marking it now could pay twice.
            $withProvider = $locked->refund_requested_at !== null
                && ($reason === null || $reason === self::REFUND_RETRYING);

            if (! $locked->isRefundable()
                || $locked->refund_required_at === null
                || $withProvider
                || $locked->refunded_at !== null) {
                throw DomainException::of(ErrorCode::RefundNotSettleable);
            }

            $from = $locked->status->value;
            $locked->forceFill(['refund_requested_at' => now(), 'refund_failure_reason' => null])->save();
            $moved = $this->move($locked, PaymentStatus::Refunded, 'admin', [
                'reason' => 'refunded_by_hand',
                'reference' => $reference,
                'by' => $admin->public_id ?? $admin->id,
            ], [
                'refund_reference' => 'manual:'.$reference,
                'refund_failure_reason' => null,
                'refunded_at' => now(),
            ]);

            app(AuditLogger::class)->record('payment.refunded_by_hand', $moved, $admin, $note, ['status' => $from], [
                'status' => PaymentStatus::Refunded->value,
                'reference' => $reference,
                'amount_minor' => (int) $moved->amount_centimes,
                'currency' => (string) $moved->currency,
            ]);

            return $moved;
        });
    }

    /** Release a refund claim that never reached the provider. */
    private function refundNotMade(Payment $payment, string $reason): void
    {
        DB::transaction(function () use ($payment, $reason): void {
            $payment->forceFill(['refund_requested_at' => null, 'refund_failure_reason' => $reason])->save();
            $this->record($payment, $payment->status, $payment->status, 'gateway', ['refund' => 'not_made', 'reason' => $reason]);
        });
    }

    /**
     * Whether a payment for this order is still being approved and has not
     * yet run past the provider's time (audit NF-021). The unpaid-order
     * expiry waits for it rather than cancelling under a customer who is
     * typing their PIN.
     */
    public function inFlightFor(Order $order): bool
    {
        return Payment::where('order_id', $order->id)
            ->where('purpose', Payment::FOR_ORDER)
            ->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Processing])
            ->where('updated_at', '>=', now()->subMinutes((int) config('payments.processing_timeout_minutes')))
            ->exists();
    }

    /**
     * Give up on payments the provider never answered for (audit NF-021).
     *
     * Every new attempt used to return the same stuck payment, so the
     * customer could never pay for the order at all.
     *
     * @return int how many were given up
     */
    public function expireStuck(): int
    {
        $stale = Payment::whereIn('status', [PaymentStatus::Pending, PaymentStatus::Processing])
            ->where('updated_at', '<', now()->subMinutes((int) config('payments.processing_timeout_minutes')))
            ->get();

        foreach ($stale as $payment) {
            $this->move($payment, PaymentStatus::Cancelled, 'timeout', ['reason' => 'no_answer_from_provider']);
        }

        return $stale->count();
    }

    /**
     * @param  array<string, mixed>  $details
     * @param  array<string, mixed>  $attributes
     */
    private function move(Payment $payment, PaymentStatus $to, string $source, array $details = [], array $attributes = [], ?string $eventId = null): Payment
    {
        return DB::transaction(function () use ($payment, $to, $source, $details, $attributes, $eventId): Payment {
            // The order first, then the payment (docs/architecture/
            // locking.md), on every path: the payment's event takes the
            // order's lock to keep the order's events in order (review F8),
            // and taking it after the payment's could deadlock with a
            // cancellation, which takes the order and then its payments.
            Order::query()->whereKey($payment->order_id)->lockForUpdate()->first(['id']);
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $from = $payment->status;

            if (! $from->canTransitionTo($to)) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, ['from' => $from->value, 'to' => $to->value]);
            }

            $payment->forceFill(['status' => $to] + array_filter($attributes, fn ($v) => $v !== null))->save();
            $this->record($payment, $from, $to, $source, $details, $eventId);

            // Counted by the "failed payments" risk rules (B4). A membership
            // payment has no order to count against.
            if ($to === PaymentStatus::Failed && $from !== $to && $payment->order_id !== null) {
                event(new PaymentFailed((int) $payment->id, (int) $payment->order_id));
            }

            $this->events->publish('payment.changed', [
                'payment_id' => $payment->public_id,
                // A wallet top-up or a Plus payment has no order.
                'order_id' => $payment->order?->public_id,
                'purpose' => (string) ($payment->getAttribute('purpose') ?? Payment::FOR_ORDER),
                'status' => $to->value,
            ], [['customer', $payment->customer_id]]);

            return $payment;
        });
    }

    /** @param  array<string, mixed>  $details */
    private function record(Payment $payment, ?PaymentStatus $from, PaymentStatus $to, string $source, array $details = [], ?string $eventId = null): void
    {
        PaymentEvent::create([
            'payment_id' => $payment->id,
            'provider_event_id' => $eventId,
            'from_status' => $from?->value,
            'to_status' => $to->value,
            'source' => $source,
            'details' => array_filter($details, fn ($v) => $v !== null) ?: null,
            'created_at' => now(),
        ]);

        // Every status a payment takes, for other systems (audit G-87). Only
        // real moves: a duplicate callback that changes nothing is not one.
        // A membership payment or a wallet top-up has no order, and the
        // published event is keyed by one (top-ups are told by the ledger).
        if ($from !== $to && $payment->order_id !== null) {
            $this->domainEvents->paymentStatusChanged($payment, $from?->value, $to->value);
        }
    }
}
