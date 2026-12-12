<?php

declare(strict_types=1);

namespace App\Application\Risk;

use App\Application\Audit\AuditLogger;
use App\Application\Money\ExchangeRates;
use App\Application\Settings\PlatformSettings;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Domain\Shared\Money;
use App\Events\RepeatedClaimsSeen;
use App\Jobs\DispatchReadyOrder;
use App\Models\Customer;
use App\Models\Driver;
use App\Models\HandoverAttempt;
use App\Models\Order;
use App\Models\RiskFlag;
use App\Models\User;
use App\Support\Security\BlindIndex;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Basic fraud and risk controls (audit G-118).
 *
 * Four plain rules, each with thresholds an administrator sets:
 *
 * - failed_handover: one driver typing many wrong handover codes;
 * - cancellations: one customer cancelling many orders;
 * - new_account_cash: a new account placing a large order to pay in cash;
 * - shared_device: many customer accounts on one phone (its install id).
 *
 * A rule raises a flag - one open flag per rule and subject, refreshed rather
 * than repeated - which administrators review and clear or confirm. With
 * hold_before_dispatch switched on, an order whose customer or phone is
 * flagged waits before a driver is sent, until an administrator releases it.
 * Nothing here cancels an order or blocks an account by itself: a false
 * positive costs a short wait, not a lost customer.
 */
final class RiskRules
{
    public const RULES = ['failed_handover', 'cancellations', 'new_account_cash', 'shared_device', 'repeated_claims',
        // Trust and safety v2 (enterprise gaps B4): a velocity rule or an
        // app integrity check held or refused something; a driver sent
        // positions made up by a mock-location app.
        'velocity', 'app_integrity', 'mock_location'];

    public function __construct(
        private readonly PlatformSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /** @return array<string, mixed> */
    public function thresholds(): array
    {
        return $this->settings->get('risk', (array) config('risk'));
    }

    /**
     * Check a new order, inside its placement transaction.
     */
    public function orderPlaced(Order $order, Customer $customer): void
    {
        $settings = $this->thresholds();
        $raised = false;

        $rule = $settings['new_account_cash'];
        if ($rule['enabled']
            && $customer->created_at !== null
            && $customer->created_at->gt(now()->subDays((int) $rule['account_age_days']))
            && $this->francTotal($order) >= (int) $rule['order_total_centimes']) {
            // Every order starts as cash on delivery; one paid online before
            // dispatch is released automatically (see mayDispatch).
            $this->raise('new_account_cash', 'customer', (string) $customer->id, [
                'customer_id' => $customer->id,
                'order_id' => $order->id,
            ], [
                'account_age_days' => (int) $customer->created_at->diffInDays(now()),
                'order_total_centimes' => $order->total_centimes,
                'currency' => (string) ($order->getAttribute('currency') ?? 'CDF'),
                'threshold_centimes' => (int) $rule['order_total_centimes'],
            ]);
            $raised = true;
        }

        $raised = $this->checkCancellations($customer, $order) || $raised;
        $raised = $this->checkSharedDevices($customer, $order) || $raised;

        // Trust and safety v2 (B4): counted by the velocity rules, and held
        // when the checks before checkout said "hold" (RiskCheckpoints).
        $context = RiskContext::fromRequest();
        app(RiskEvents::class)->record('order_placed', $context, BlindIndex::phone($customer->getAttribute('phone')), $customer->user_id, $order->id);
        $verdict = request()->attributes->get('risk.checkout');
        if (is_array($verdict) && ($verdict['action'] ?? null) === 'hold') {
            $this->raise(RiskCheckpoints::flagRule($verdict['hits']), 'customer', (string) $customer->id, [
                'customer_id' => $customer->id,
                'order_id' => $order->id,
            ], RiskCheckpoints::flagDetails($verdict['hits'], 'hold', $context));
            $order->forceFill(['risk_hold_at' => now()])->save();
        }

        // An open flag from earlier (a confirmed serial canceller placing
        // again) also holds this order.
        $raised = $raised || RiskFlag::query()->where('status', 'open')->where('customer_id', $customer->id)->exists();

        if ($raised && (bool) $settings['hold_before_dispatch']) {
            $order->forceFill(['risk_hold_at' => now()])->save();
        }
    }

    /** After a customer cancels: catch a pattern before the next order. */
    public function customerCancelled(Order $order): void
    {
        $customer = Customer::query()->find($order->customer_id);

        if ($customer instanceof Customer) {
            $this->checkCancellations($customer, null);
        }

        // For the velocity rules (B4), from the phone the order came from.
        app(RiskEvents::class)->recordForOrder('order_cancelled', (int) $order->id);
    }

    /**
     * A flag on a customer from the trust and safety checks (B4).
     *
     * @param  array<string, mixed>  $details
     */
    public function flagCustomer(string $rule, int $customerId, ?int $orderId, array $details): RiskFlag
    {
        return $this->raise($rule, 'customer', (string) $customerId, ['customer_id' => $customerId, 'order_id' => $orderId], $details);
    }

    /**
     * A flag on a driver from the trust and safety checks (B4).
     *
     * @param  array<string, mixed>  $details
     */
    public function flagDriver(string $rule, int $driverId, array $details): RiskFlag
    {
        return $this->raise($rule, 'driver', (string) $driverId, ['driver_id' => $driverId], $details);
    }

    /**
     * The customer behind a login, as the checks before checkout need it:
     * its id and phone number (E.164).
     *
     * @return array{customer_id: int, phone: string|null}|null
     */
    public function customerOf(int $userId): ?array
    {
        $customer = Customer::query()->where('user_id', $userId)->first();

        return $customer === null ? null : [
            'customer_id' => (int) $customer->id,
            'phone' => $customer->getAttribute('phone'),
        ];
    }

    /**
     * Whether two logins were ever signed in on the same phone (one person
     * referring themselves, B4).
     */
    public function sharedInstall(int $userA, int $userB): bool
    {
        return DB::table('device_accounts')->where('app', 'customer')->where('user_id', $userA)
            ->whereIn('install_id', DB::table('device_accounts')->where('app', 'customer')->where('user_id', $userB)->select('install_id'))
            ->exists();
    }

    /**
     * A customer reported more problems with their orders in a short time
     * than the automatic resolution rules allow (package "After ordering").
     * The flag is for a person to review; with hold_before_dispatch on, the
     * customer's next orders wait for that review, as for any open flag.
     */
    public function repeatedClaims(RepeatedClaimsSeen $event): void
    {
        $this->raise('repeated_claims', 'customer', (string) $event->customerId, [
            'customer_id' => $event->customerId,
            'order_id' => $event->orderId,
        ], [
            'claims' => $event->claims,
            'window_days' => $event->windowDays,
        ]);
    }

    /** After a wrong handover code. */
    public function handoverFailed(Driver $driver): void
    {
        $rule = $this->thresholds()['failed_handover'];

        if (! $rule['enabled']) {
            return;
        }

        $failures = HandoverAttempt::query()
            ->where('driver_id', $driver->id)
            ->where('result', '!=', 'success')
            ->where('attempted_at', '>=', now()->subHours((int) $rule['window_hours']))
            ->count();

        if ($failures >= (int) $rule['count']) {
            $this->raise('failed_handover', 'driver', (string) $driver->id, ['driver_id' => $driver->id], [
                'failed_codes' => $failures,
                'window_hours' => (int) $rule['window_hours'],
            ]);
        }
    }

    /**
     * Whether an order may be sent to drivers now.
     *
     * A held order waits, except one held only because a new account would
     * pay in cash and that has since been paid online.
     */
    public function mayDispatch(Order $order): bool
    {
        if ($order->getAttribute('risk_hold_at') === null || $order->getAttribute('risk_released_at') !== null) {
            return true;
        }

        $openRules = RiskFlag::query()
            ->where('status', 'open')
            ->where(fn ($q) => $q->where('order_id', $order->id)->orWhere('customer_id', $order->customer_id))
            ->pluck('rule')
            ->unique()
            ->values()
            ->all();

        if ($openRules === [] || ($openRules === ['new_account_cash'] && $order->paymentState() === 'paid')) {
            $order->forceFill(['risk_released_at' => now()])->save();

            return true;
        }

        return false;
    }

    /**
     * An administrator lets a held order go to drivers.
     */
    public function release(Order $order, User $actor, ?string $note): Order
    {
        if ($order->getAttribute('risk_hold_at') === null || $order->getAttribute('risk_released_at') !== null) {
            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'hint' => __('This order is not on hold.'),
            ]);
        }

        DB::transaction(function () use ($order, $actor, $note): void {
            $order->forceFill(['risk_released_at' => now(), 'risk_released_by' => $actor->id])->save();

            $this->audit->record('order.risk_hold_released', $order, $actor, $note);
        });

        // A ready order goes out now rather than waiting for the next sweep.
        if ($order->status === OrderStatus::Ready && $order->getAttribute('fulfilment') !== 'pickup') {
            DB::afterCommit(fn () => DispatchReadyOrder::dispatch($order->id));
        }

        return $order->fresh() ?? $order;
    }

    /**
     * An administrator decides a flag: "cleared" (nothing wrong) or
     * "confirmed" (real abuse, already dealt with by suspending the account
     * or cancelling the order). Clearing the last open flag on a held order
     * releases it.
     */
    public function resolve(RiskFlag $flag, string $decision, User $actor, ?string $note): RiskFlag
    {
        if ($flag->status !== 'open') {
            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'hint' => __('This flag has already been decided.'),
            ]);
        }

        return DB::transaction(function () use ($flag, $decision, $actor, $note): RiskFlag {
            $flag->forceFill([
                'status' => $decision,
                'resolution_note' => $note,
                'resolved_by' => $actor->id,
                'resolved_at' => now(),
            ])->save();

            $this->audit->record('risk.flag.'.$decision, $flag, $actor, $note, after: ['rule' => $flag->rule]);

            if ($decision === 'cleared' && $flag->order_id !== null) {
                $order = Order::query()->find($flag->order_id);
                $stillFlagged = RiskFlag::query()
                    ->where('status', 'open')
                    ->where(fn ($q) => $q->where('order_id', $flag->order_id)->orWhere('customer_id', $order?->customer_id))
                    ->exists();

                if ($order instanceof Order && ! $stillFlagged
                    && $order->getAttribute('risk_hold_at') !== null && $order->getAttribute('risk_released_at') === null) {
                    $this->release($order, $actor, __('Every flag on this order was cleared.'));
                }
            }

            return $flag->fresh() ?? $flag;
        });
    }

    private function checkCancellations(Customer $customer, ?Order $order): bool
    {
        $rule = $this->thresholds()['cancellations'];

        if (! $rule['enabled']) {
            return false;
        }

        $cancelled = Order::query()
            ->where('customer_id', $customer->id)
            ->where('status', OrderStatus::Cancelled->value)
            ->where('cancellation_code', CancellationReason::CustomerCancelled->value)
            ->where('cancelled_at', '>=', now()->subDays((int) $rule['window_days']))
            ->count();

        if ($cancelled < (int) $rule['count']) {
            return false;
        }

        $this->raise('cancellations', 'customer', (string) $customer->id, [
            'customer_id' => $customer->id,
            'order_id' => $order?->id,
        ], [
            'cancelled_orders' => $cancelled,
            'window_days' => (int) $rule['window_days'],
        ]);

        return true;
    }

    private function checkSharedDevices(Customer $customer, Order $order): bool
    {
        $rule = $this->thresholds()['shared_device'];

        if (! $rule['enabled'] || $customer->user_id === null) {
            return false;
        }

        // From the history of sign-ins per install: device_tokens holds only
        // the latest account on each phone.
        $installs = DB::table('device_accounts')
            ->where('user_id', $customer->user_id)
            ->where('app', 'customer')
            ->pluck('install_id')
            ->unique();

        $raised = false;

        foreach ($installs as $install) {
            $accounts = DB::table('device_accounts')
                ->where('app', 'customer')
                ->where('install_id', $install)
                ->distinct()
                ->count('user_id');

            if ($accounts >= (int) $rule['accounts']) {
                $this->raise('shared_device', 'device', (string) $install, [
                    'customer_id' => $customer->id,
                    'order_id' => $order->id,
                ], [
                    'accounts_on_device' => $accounts,
                    'install_id' => (string) $install,
                ]);
                $raised = true;
            }
        }

        return $raised;
    }

    /**
     * One open flag per rule and subject, refreshed with the latest numbers.
     *
     * @param  array{customer_id?: ?int, driver_id?: ?int, order_id?: ?int}  $links
     * @param  array<string, mixed>  $details
     */
    private function raise(string $rule, string $subjectType, string $subjectKey, array $links, array $details): RiskFlag
    {
        $find = fn (): ?RiskFlag => RiskFlag::query()
            ->where('rule', $rule)
            ->where('subject_type', $subjectType)
            ->where('subject_key', $subjectKey)
            ->where('status', 'open')
            ->first();

        $existing = $find();

        if ($existing !== null) {
            $existing->forceFill(array_filter($links, fn ($v) => $v !== null) + ['details' => $details])->save();

            return $existing;
        }

        try {
            return DB::transaction(fn (): RiskFlag => RiskFlag::create([
                'rule' => $rule,
                'subject_type' => $subjectType,
                'subject_key' => $subjectKey,
                'customer_id' => $links['customer_id'] ?? null,
                'driver_id' => $links['driver_id'] ?? null,
                'order_id' => $links['order_id'] ?? null,
                'details' => $details,
                'status' => 'open',
            ]));
        } catch (UniqueConstraintViolationException) {
            // Raised at the same instant by another request: refresh that one.
            $winner = $find();

            if ($winner === null) {
                throw new \RuntimeException('A risk flag clashed and then vanished.');
            }

            $winner->forceFill(['details' => $details])->save();

            return $winner;
        }
    }

    /**
     * The order's total in francs, the money the thresholds are set in
     * (audit G-122). A dollar order is converted at the administrators'
     * rate; with no rate its total is not compared, rather than its cents
     * being read as centimes.
     */
    private function francTotal(Order $order): int
    {
        $currency = (string) ($order->getAttribute('currency') ?? 'CDF');

        if ($currency === Currency::CDF->value) {
            return (int) $order->total_centimes;
        }

        $rates = app(ExchangeRates::class);

        return $rates->rateFor(Currency::from($currency), Currency::CDF) === null
            ? 0
            : $rates->convert(Money::of((int) $order->total_centimes, $currency), Currency::CDF)->minor;
    }
}
