<?php

declare(strict_types=1);

namespace App\Application\Disputes;

use App\Application\Settings\PlatformSettings;
use App\Domain\Orders\OrderStatus;
use App\Domain\Payments\PaymentStatus;
use App\Events\CompensationGranted;
use App\Events\RepeatedClaimsSeen;
use App\Models\Dispute;
use App\Models\Order;
use App\Models\Payment;
use App\Models\RiskFlag;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Automatic resolution of a problem reported on an order (package "After
 * ordering", item 2; docs/ops/order-help.md).
 *
 * A small, clear problem from a customer with a clean record is settled at
 * once - points added to their account, or a refund of a mobile-money
 * payment - instead of waiting for support. The rules are the
 * administrators' (console > Support > Automatic resolution, stored under
 * "auto_resolution"; defaults in config/support.php). Every check is run
 * and its answer kept on the dispute (auto_decision), whatever the outcome,
 * and the decision is on the audit trail. Anything a check stops stays a
 * case for a person, with the reason, and the customer is told when to
 * expect an answer.
 *
 * The checks, in order:
 * - the switch is on, and the rule for this kind of problem is on;
 * - it is the customer's first report on this order;
 * - the order was delivered, in francs, and the problem reported within
 *   the allowed hours;
 * - the lines chosen are worth something and no more than the rule's limit
 *   or what is left of the order after earlier refunds;
 * - a photo was sent when the rule asks for one;
 * - the customer has enough delivered orders behind them;
 * - no open risk flag on the customer (Risk module);
 * - not too many problems in 30 days - over that the customer is flagged
 *   for the risk team (RepeatedClaimsSeen);
 * - no more than the daily number and amount settled automatically.
 */
final class AutoResolution
{
    public const KEY = 'auto_resolution';

    public function __construct(
        private readonly PlatformSettings $settings,
        private readonly Disputes $disputes,
    ) {}

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return $this->settings->get(self::KEY, (array) config('support.auto_resolution'));
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public function change(array $changes, User $actor): array
    {
        return $this->settings->put(self::KEY, (array) config('support.auto_resolution'), $changes, $actor);
    }

    /**
     * Consider a dispute a customer has just opened. Returns what happened,
     * for the app to say: settled ('points' or 'refund', with the amount),
     * or 'case' with the reason.
     *
     * @return array{outcome: string, amount_minor: int, points: ?int, reason: ?string}
     */
    public function consider(Dispute $dispute, Order $order, int $photoCount): array
    {
        return DB::transaction(function () use ($dispute, $order, $photoCount): array {
            // One customer's claims are decided one at a time, so two sent
            // together cannot both slip under the daily limit.
            DB::select('select pg_advisory_xact_lock(hashtext(?))', ['auto-resolution:customer:'.$order->customer_id]);

            // The report, then its order, in the order a decision by support
            // takes them (Disputes::transition): a refund from a support chat
            // locks the order too, so it cannot land between the check of
            // what was already given back and the points (security review).
            Dispute::query()->whereKey($dispute->getKey())->lockForUpdate()->first(['id']);
            $order = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();

            $rules = $this->rules();
            $reason = (string) $dispute->getAttribute('reason_code');
            $rule = is_array($rules['reasons'][$reason] ?? null) ? $rules['reasons'][$reason] : null;
            $amount = (int) ($dispute->getAttribute('claimed_minor') ?? 0);
            $checks = [];

            $fail = function (string $why) use ($dispute, &$checks, $amount): array {
                $checks[] = ['check' => $why, 'passed' => false];
                $this->disputes->noteAutomaticDecision($dispute, ['outcome' => 'case', 'stopped_by' => $why, 'amount_minor' => $amount, 'checks' => $checks]);

                return ['outcome' => 'case', 'amount_minor' => $amount, 'points' => null, 'reason' => $why];
            };
            $pass = function (string $what) use (&$checks): void {
                $checks[] = ['check' => $what, 'passed' => true];
            };

            // Many problems in 30 days: the risk team is told whatever the
            // rules decide about this one, also with them switched off.
            $customerDisputes = Dispute::query()->where('opened_by_party', 'customer')
                ->whereIn('order_id', Order::query()->where('customer_id', $order->customer_id)->select('id'));
            $claims = (clone $customerDisputes)->where('created_at', '>=', now()->subDays(30))->count();
            $tooMany = $claims > (int) ($rules['max_claims_30_days'] ?? 3);
            if ($tooMany) {
                event(new RepeatedClaimsSeen((int) $order->customer_id, (int) $order->id, $claims, 30));
            }

            if (! (bool) ($rules['enabled'] ?? false)) {
                return $fail('switched_off');
            }
            if ($rule === null || ! (bool) ($rule['enabled'] ?? false)) {
                return $fail('not_automatic_for_this_problem');
            }
            $pass('rule_on');

            // A second complaint on one order is for a person to look at,
            // with the first one beside it (QA D7).
            if (Dispute::query()->where('order_id', $order->id)->where('opened_by_party', 'customer')->whereKeyNot($dispute->getKey())->exists()) {
                return $fail('repeat_on_order');
            }
            $pass('first_on_order');

            $deliveredAt = $order->getAttribute('delivered_at');
            if ($order->status !== OrderStatus::Delivered || ! $deliveredAt instanceof \DateTimeInterface) {
                return $fail('not_delivered');
            }
            if (($order->currency ?? 'CDF') !== 'CDF') {
                return $fail('not_in_francs');
            }
            if ($deliveredAt < now()->subHours(max(1, (int) ($rules['within_hours'] ?? 48)))) {
                return $fail('reported_too_late');
            }
            $pass('delivered_recently');

            if ($amount <= 0) {
                return $fail('no_amount');
            }
            // What was already given back on this order counts (QA D1).
            if ($amount > (int) ($rule['max_centimes'] ?? 0) || $amount > Disputes::refundableLeft($order)) {
                return $fail('over_the_limit');
            }
            $pass('within_the_limit');

            if ((bool) ($rule['photo_required'] ?? false) && $photoCount === 0) {
                return $fail('photo_needed');
            }
            $pass('photo');

            $delivered = Order::query()->where('customer_id', $order->customer_id)->where('status', OrderStatus::Delivered->value)->count();
            if ($delivered < (int) ($rules['min_delivered_orders'] ?? 0)) {
                return $fail('new_customer');
            }
            $pass('order_history');

            if (RiskFlag::query()->where('status', 'open')->where('customer_id', $order->customer_id)->exists()) {
                return $fail('customer_flagged');
            }
            $pass('no_risk_flag');

            if ($tooMany) {
                return $fail('too_many_claims');
            }
            $pass('claims_in_30_days');

            $today = (clone $customerDisputes)->whereNotNull('auto_resolved_at')->where('auto_resolved_at', '>=', now()->subDay());
            if ((clone $today)->count() >= (int) ($rules['daily_count_per_customer'] ?? 1)
                || (int) (clone $today)->sum('resolution_amount_minor') + $amount > (int) ($rules['daily_centimes_per_customer'] ?? 0)) {
                return $fail('daily_limit');
            }
            $pass('daily_limit');

            // Settled. A refund needs a mobile-money payment to refund; a
            // cash order is made good in points.
            $refundable = ($rule['outcome'] ?? 'points') === 'refund' && Payment::query()
                ->where('order_id', $order->id)
                ->where('purpose', Payment::FOR_ORDER)
                ->where('status', PaymentStatus::Succeeded)
                ->whereNull('refund_required_at')
                ->exists();

            $points = null;
            if (! $refundable) {
                $granted = new CompensationGranted(
                    customerId: (int) $order->customer_id,
                    orderId: (int) $order->id,
                    amountMinor: $amount,
                    currency: (string) ($order->currency ?? 'CDF'),
                    disputeReference: (string) $dispute->getAttribute('public_id'),
                );
                event($granted);
                $points = $granted->pointsGiven;

                if ($points === null || $points < 1) {
                    return $fail('points_not_given');
                }
            }

            $outcome = $refundable ? 'refund' : 'points';
            $this->disputes->resolveAutomatically(
                $dispute,
                $order,
                $refundable ? 'refund_customer' : 'credit_customer_points',
                $amount,
                (bool) ($rule['charge_restaurant'] ?? false),
                // Whether the restaurant pays it, kept for the order pages (QA D10).
                ['outcome' => $outcome, 'amount_minor' => $amount, 'points' => $points, 'charge_restaurant' => (bool) ($rule['charge_restaurant'] ?? false), 'checks' => $checks],
            );

            return ['outcome' => $outcome, 'amount_minor' => $amount, 'points' => $points, 'reason' => null];
        });
    }

    /** What the customer is told about an outcome, in their language. */
    public static function message(array $result, ?string $respondBy): string
    {
        $amount = number_format(intdiv($result['amount_minor'], 100), 0, ',', ' ').' FC';

        return match ($result['outcome']) {
            'points' => __('Sorry about that. We have added :points points (:amount) to your account.', ['points' => (string) $result['points'], 'amount' => $amount]),
            'refund' => __('Sorry about that. We are refunding :amount to the mobile money account you paid with.', ['amount' => $amount]),
            default => $respondBy === null
                ? __('Thank you. Our team will look at it and reply soon.')
                : __('Thank you. Our team will look at it and reply by :time.', ['time' => $respondBy]),
        };
    }
}
