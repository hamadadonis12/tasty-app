<?php

declare(strict_types=1);

namespace App\Application\Payments;

use App\Application\Events\DomainEvents;
use App\Application\Realtime\EventBus;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Orders\OrderStatus;
use App\Domain\Payments\PaymentGateway;
use App\Domain\Payments\PaymentMethod;
use App\Domain\Payments\PaymentStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentEvent;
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
 */
final class PaymentService
{
    public function __construct(
        private readonly PaymentGateway $gateway,
        private readonly EventBus $events,
        private readonly DomainEvents $domainEvents,
    ) {}

    public function start(Order $order, Customer $customer, PaymentMethod $method, string $payerPhone): Payment
    {
        $payer = PhoneNumber::parse($payerPhone);

        [$payment, $created] = DB::transaction(function () use ($order, $customer, $method, $payer): array {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            // Nothing to pay for once the order is over (audit NF-023).
            if (in_array($order->status, [OrderStatus::Cancelled, OrderStatus::Delivered], true)) {
                throw DomainException::of(ErrorCode::PaymentNotPossible);
            }

            $live = Payment::where('order_id', $order->id)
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
                'amount_centimes' => $order->total_centimes,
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
            $payment = Payment::where('provider', $provider)
                ->where('provider_reference', $callback['reference'])
                ->lockForUpdate()
                ->first();

            if ($payment === null) {
                throw DomainException::of(ErrorCode::NotFound);
            }

            if ($payment->events()->where('provider_event_id', $callback['event_id'])->exists()) {
                return $payment;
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

                if ($to === PaymentStatus::Succeeded) {
                    Log::critical('A provider reported success for a payment that had already ended. Reconcile by hand.', [
                        'payment' => $payment->public_id,
                        'status' => $payment->status->value,
                        'provider' => $provider,
                    ]);

                    // Money moved for a payment we gave up on: it is owed
                    // back, and flagged where operations will see it.
                    $payment->forceFill(['refund_required_at' => now()])->save();
                }

                return $payment;
            }

            return $this->move($payment, $to, 'provider', ['reason' => $callback['reason']], [
                'failure_reason' => $to === PaymentStatus::Failed ? $callback['reason'] : null,
                'succeeded_at' => $to === PaymentStatus::Succeeded ? now() : null,
            ], $callback['event_id']);
        });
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
     * applied. A payment that succeeded is flagged for a refund - the
     * provider's refund call is not connected yet, so operations settles it
     * from the flagged list rather than the money staying with us silently.
     */
    public function orderCancelled(Order $order): void
    {
        $payments = Payment::where('order_id', $order->id)
            ->whereIn('status', [PaymentStatus::Pending, PaymentStatus::Processing, PaymentStatus::Succeeded])
            ->get();

        foreach ($payments as $payment) {
            if ($payment->status === PaymentStatus::Succeeded) {
                $payment->forceFill(['refund_required_at' => now()])->save();
                $this->record($payment, PaymentStatus::Succeeded, PaymentStatus::Succeeded, 'system', ['refund_required' => 'order_cancelled']);

                continue;
            }

            $this->move($payment, PaymentStatus::Cancelled, 'system', ['reason' => 'order_cancelled']);
        }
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
            $payment = Payment::whereKey($payment->id)->lockForUpdate()->firstOrFail();
            $from = $payment->status;

            if (! $from->canTransitionTo($to)) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, ['from' => $from->value, 'to' => $to->value]);
            }

            $payment->forceFill(['status' => $to] + array_filter($attributes, fn ($v) => $v !== null))->save();
            $this->record($payment, $from, $to, $source, $details, $eventId);

            $this->events->publish('payment.changed', [
                'payment_id' => $payment->public_id,
                'order_id' => $payment->order->public_id,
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
        if ($from !== $to) {
            $this->domainEvents->paymentStatusChanged($payment, $from?->value, $to->value);
        }
    }
}
