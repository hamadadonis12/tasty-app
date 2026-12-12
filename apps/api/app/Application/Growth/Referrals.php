<?php

declare(strict_types=1);

namespace App\Application\Growth;

use App\Application\Money\ExchangeRates;
use App\Application\Risk\PromoLimits;
use App\Application\Risk\RiskContext;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Domain\Shared\Money;
use App\Models\Customer;
use App\Models\LoyaltyEntry;
use App\Models\Order;
use App\Models\Referral;
use App\Models\ReferralCode;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Referral codes (audit G-127).
 *
 * Every customer has a code to share. A new customer may enter one code,
 * within a month of signing up and before their first order. The referrer is
 * rewarded with points when that customer's first order is delivered - never
 * at signup - and at most a set number of times a month.
 */
final class Referrals
{
    /** No 0/O or 1/I/L: codes are read out loud and typed on phones. */
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function codeFor(Customer $customer): string
    {
        $existing = ReferralCode::where('customer_id', $customer->id)->value('code');

        if (is_string($existing)) {
            return $existing;
        }

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
            }

            try {
                return DB::transaction(fn (): string => (string) ReferralCode::create([
                    'customer_id' => $customer->id,
                    'code' => $code,
                ])->getAttribute('code'));
            } catch (QueryException $e) {
                if (($e->errorInfo[0] ?? null) !== '23505') {
                    throw $e;
                }

                // Taken by somebody else (or by this customer, concurrently).
                $existing = ReferralCode::where('customer_id', $customer->id)->value('code');
                if (is_string($existing)) {
                    return $existing;
                }
            }
        }

        throw new \RuntimeException('Could not allocate a referral code.');
    }

    /**
     * A new customer enters the code of the friend who invited them.
     */
    public function apply(Customer $referee, string $code): Referral
    {
        return DB::transaction(function () use ($referee, $code): Referral {
            DB::table('customers')->where('id', $referee->id)->lockForUpdate()->first();

            $owner = ReferralCode::where('code', DiscountCodes::normalise($code))->first();

            if ($owner === null) {
                $this->refuse('unknown');
            }

            if ((int) $owner->getAttribute('customer_id') === (int) $referee->id) {
                $this->refuse('own_code');
            }

            if (Referral::where('referee_customer_id', $referee->id)->exists()) {
                $this->refuse('already_referred');
            }

            if (Order::where('customer_id', $referee->id)->where('status', '!=', OrderStatus::Cancelled->value)->exists()) {
                $this->refuse('already_ordered');
            }

            $days = (int) config('growth.referrals.apply_within_days');
            if ($referee->created_at !== null && $referee->created_at->lt(now()->subDays($days))) {
                $this->refuse('too_late');
            }

            // One referred account per phone and number, and never from the
            // phone of the account that shared the code (B4).
            $limits = app(PromoLimits::class);
            $context = RiskContext::fromRequest();
            $referrerUser = Customer::query()->whereKey($owner->getAttribute('customer_id'))->value('user_id');
            $limits->checkReferral((int) $referee->id, $referee->user_id === null ? null : (int) $referee->user_id,
                $referrerUser === null ? null : (int) $referrerUser, $context, $referee->getAttribute('phone'));
            $limits->record('referral', 'any', (int) $referee->id, null, $context, $referee->getAttribute('phone'));

            return Referral::create([
                'referrer_customer_id' => $owner->getAttribute('customer_id'),
                'referee_customer_id' => $referee->id,
                'status' => 'pending',
            ]);
        });
    }

    /**
     * Called when an order is delivered. Rewards the referrer of this
     * customer if this is the delivery that qualifies.
     */
    public function orderDelivered(Order $order): void
    {
        if ($order->status !== OrderStatus::Delivered) {
            return;
        }

        $referral = Referral::where('referee_customer_id', $order->customer_id)
            ->where('status', 'pending')
            ->lockForUpdate()
            ->first();

        if ($referral === null) {
            return;
        }

        // Only the first delivered order counts.
        $earlier = Order::where('customer_id', $order->customer_id)
            ->where('status', OrderStatus::Delivered->value)
            ->where('id', '!=', $order->id)
            ->exists();
        if ($earlier) {
            $referral->forceFill(['status' => 'void', 'void_code' => 'not_first_order'])->save();

            return;
        }

        if ($this->francValue($order) < (int) config('growth.referrals.min_order_centimes')) {
            // Too small to qualify. Only the first order counts, so the
            // referral ends here rather than waiting for a bigger one.
            $referral->forceFill(['status' => 'void', 'void_code' => 'order_below_minimum', 'qualifying_order_id' => $order->id])->save();

            return;
        }

        /*
         * The referrer's row is locked before counting (review F10): two of
         * their referees delivered at the same moment both read the count
         * below the cap and both rewarded. Now the second waits and counts
         * the first.
         */
        DB::table('customers')->where('id', $referral->getAttribute('referrer_customer_id'))->lockForUpdate()->value('id');

        $rewardedThisMonth = Referral::where('referrer_customer_id', $referral->getAttribute('referrer_customer_id'))
            ->where('status', 'rewarded')
            ->where('rewarded_at', '>=', now()->subDays(30))
            ->count();
        if ($rewardedThisMonth >= (int) config('growth.referrals.max_rewards_per_month')) {
            $referral->forceFill(['status' => 'void', 'void_code' => 'referrer_monthly_limit', 'qualifying_order_id' => $order->id])->save();

            return;
        }

        $points = (int) config('growth.referrals.reward_points');

        try {
            DB::transaction(fn () => LoyaltyEntry::create([
                'customer_id' => $referral->getAttribute('referrer_customer_id'),
                'reason' => 'referral',
                'points' => $points,
                'order_id' => $order->id,
                'note' => null,
                'occurred_at' => now(),
            ]));
        } catch (QueryException $e) {
            // Already rewarded for this order (a retried completion).
            if (($e->errorInfo[0] ?? null) !== '23505') {
                throw $e;
            }
        }

        $referral->forceFill([
            'status' => 'rewarded',
            'qualifying_order_id' => $order->id,
            'reward_points' => $points,
            'rewarded_at' => now(),
        ])->save();
    }

    /**
     * The food bought, after discounts, in francs (review F10). The total
     * also counted the delivery and small-order fees and tax, so fees alone
     * could make a tiny first order qualify.
     */
    private function francValue(Order $order): int
    {
        $currency = (string) ($order->currency ?? 'CDF');
        $food = max(0, (int) $order->subtotal_centimes - (int) $order->discount_centimes);

        if ($currency === Currency::CDF->value) {
            return $food;
        }

        $rates = app(ExchangeRates::class);

        return $rates->rateFor(Currency::from($currency), Currency::CDF) === null
            ? 0
            : $rates->convert(Money::of($food, $currency), Currency::CDF)->minor;
    }

    private function refuse(string $reason): never
    {
        $messages = [
            'unknown' => __('That referral code does not exist.'),
            'own_code' => __('You cannot use your own referral code.'),
            'already_referred' => __('A referral code has already been added to this account.'),
            'already_ordered' => __('Referral codes are for new customers before their first order.'),
            'too_late' => __('Referral codes must be added within a month of signing up.'),
        ];

        throw DomainException::of(ErrorCode::ReferralNotAllowed, ['reason' => $reason], $messages[$reason]);
    }
}
