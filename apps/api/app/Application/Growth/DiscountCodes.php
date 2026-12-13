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
use App\Models\Branch;
use App\Models\Customer;
use App\Models\DiscountCode;
use App\Models\DiscountRedemption;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Discount codes at checkout (audit G-127).
 *
 * The limits are the point: a code has a total number of uses, a number per
 * customer, an optional minimum basket, a cap on the discount, dates, and can
 * be tied to a restaurant, a city, one customer or a customer's first order. All of them are
 * checked when the cart is priced and again when the order is placed, under
 * the customer's lock and a lock on the code - two phones racing for the last
 * use get one success and one refusal. A code used on an order that is then
 * cancelled is released, so it was never really spent.
 *
 * TastyLife funds these discounts: what the restaurant is settled on is its
 * food subtotal, unchanged.
 */
final class DiscountCodes
{
    /**
     * Wrong codes one account may try before it has to wait (staging QA R7).
     * Real customers mistype a code once or twice; a run of wrong ones is
     * someone guessing.
     */
    public const WRONG_CODE_ATTEMPTS = 5;

    /** How long the wrong codes are counted, and the wait once over. */
    public const WRONG_CODE_WINDOW_SECONDS = 600;

    public static function wrongCodeKey(Customer $customer): string
    {
        return 'discount-code-wrong:'.$customer->getKey();
    }

    /** At most this many codes in one customer's list. */
    private const MOST_LISTED = 50;

    public function __construct(private readonly ExchangeRates $rates) {}

    public static function normalise(string $code): string
    {
        return strtoupper(preg_replace('/\s+/', '', $code) ?? '');
    }

    /**
     * What this code takes off this basket, or a refusal saying why.
     *
     * @return array{code_id: int, code: string, amount_minor: int, currency: string}
     */
    public function quote(string $code, Customer $customer, Branch $branch, Money $subtotal, bool $lock = false): array
    {
        // Too many wrong codes from this account: nothing is checked, not
        // even a real code, so a guesser learns nothing while it waits
        // (staging QA R7: nine quick wrong codes were never slowed down).
        $guesses = self::wrongCodeKey($customer);
        if (RateLimiter::tooManyAttempts($guesses, self::WRONG_CODE_ATTEMPTS)) {
            $wait = RateLimiter::availableIn($guesses);
            $this->refuse('too_many_attempts', ['retry_after' => $wait, 'retry_after_minutes' => max(1, (int) ceil($wait / 60))]);
        }

        $query = DiscountCode::where('code', self::normalise($code));
        $record = $lock ? $query->lockForUpdate()->first() : $query->first();

        if ($record === null) {
            RateLimiter::hit($guesses, self::WRONG_CODE_WINDOW_SECONDS);
            $this->refuse('unknown');
        }

        $this->check($record, $customer, $branch);

        // Vouchers (close-out): at most N earlier orders, or none for N days.
        $maxPrevious = $record->getAttribute('max_previous_orders');
        $lapsedDays = $record->getAttribute('lapsed_days');
        if ($maxPrevious !== null || $lapsedDays !== null) {
            $earlier = Order::where('customer_id', $customer->id)->where('status', '!=', OrderStatus::Cancelled->value);
            if ($maxPrevious !== null && (clone $earlier)->count() > (int) $maxPrevious) {
                $this->refuse('too_many_orders');
            }
            if ($lapsedDays !== null && (clone $earlier)->where('created_at', '>=', now()->subDays((int) $lapsedDays))->exists()) {
                $this->refuse('ordered_recently');
            }
        }

        // The same code, or a second "first order", from another account on
        // this phone or with this number (enterprise gaps B4).
        $limits = app(PromoLimits::class);
        $context = RiskContext::fromRequest();
        $limits->check('discount_code', (string) $record->getKey(), (int) $customer->id, $context, $customer->getAttribute('phone'));
        if ($record->getAttribute('first_order_only')) {
            $limits->check('first_order', 'any', (int) $customer->id, $context, $customer->getAttribute('phone'));
        }

        $codeCurrency = Currency::from((string) $record->getAttribute('currency'));
        $minimum = $this->in(Money::of((int) $record->getAttribute('min_subtotal_minor'), $codeCurrency), $subtotal->currency);
        if ($subtotal->minor < $minimum) {
            $this->refuse('minimum_not_met', ['minimum_minor' => $minimum, 'currency' => $subtotal->currency->value]);
        }

        $amount = $record->getAttribute('kind') === 'percent'
            ? intdiv($subtotal->minor * (int) $record->getAttribute('percent_bps'), 10000)
            : $this->in(Money::of((int) $record->getAttribute('amount_minor'), $codeCurrency), $subtotal->currency);

        $cap = $record->getAttribute('max_discount_minor');
        if ($cap !== null) {
            $amount = min($amount, $this->in(Money::of((int) $cap, $codeCurrency), $subtotal->currency));
        }

        // Never more than the food: the delivery fee is always paid.
        $amount = max(0, min($amount, $subtotal->minor));

        /*
         * A budget is the most the code may give away in total (close-out:
         * vouchers). The last order before it runs out gets what is left;
         * after that the code is refused, as a used-up code is.
         */
        $budget = $record->getAttribute('budget_minor');
        if ($budget !== null) {
            $left = max(0, (int) $budget - (int) $record->getAttribute('spent_minor'));
            if ($left === 0) {
                $this->refuse('budget_spent');
            }
            $amount = min($amount, $this->in(Money::of($left, $codeCurrency), $subtotal->currency));
        }

        return [
            'code_id' => (int) $record->getKey(),
            'code' => (string) $record->getAttribute('code'),
            'amount_minor' => $amount,
            'currency' => $subtotal->currency->value,
        ];
    }

    /**
     * The codes this customer can use now, for "My codes" (plan A2): the
     * advertised codes and the ones given to them, each passed through the same
     * checks as checkout (check() below), so the list never offers a code
     * checkout would refuse for a reason other than the basket itself.
     *
     * With the branch of the customer's bag, each code also says whether it
     * works for that restaurant (`applies_to_bag`) and, when it does not,
     * why, in checkout's own words. Without one, `applies_to_bag` is null.
     * The minimum order is a condition shown, not checked: the list does
     * not know the basket.
     *
     * @return list<array{code: DiscountCode, for_you: bool, applies_to_bag: bool|null, bag_reason: string|null, bag_message: string|null}>
     */
    public function availableTo(Customer $customer, ?string $branchPublicId = null): array
    {
        $branch = $branchPublicId === null ? null : Branch::where('public_id', $branchPublicId)->first();
        $now = now();

        $candidates = DiscountCode::query()
            ->with(['restaurant:id,public_id,name', 'city:id,public_id,name'])
            ->where('active', true)
            ->where('starts_at', '<=', $now)
            ->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $now))
            ->where(fn (Builder $q) => $q->whereNull('max_uses_total')->orWhereColumn('uses_count', '<', 'max_uses_total'))
            ->where(fn (Builder $q) => $q->where('customer_id', $customer->id)
                ->orWhere(fn (Builder $advertised) => $advertised->where('advertised', true)->whereNull('customer_id')))
            // Ending soonest first; codes with no end after.
            ->orderByRaw('ends_at is null, ends_at')
            ->orderBy('id')
            ->limit(self::MOST_LISTED)
            ->get();

        $found = [];
        foreach ($candidates as $record) {
            if ($this->refusal($record, $customer, null) !== null) {
                continue;
            }

            $bag = $branch === null ? null : $this->refusal($record, $customer, $branch);

            $found[] = [
                'code' => $record,
                'for_you' => $record->getAttribute('customer_id') !== null,
                'applies_to_bag' => $branch === null ? null : $bag === null,
                'bag_reason' => $bag?->details['reason'] ?? null,
                'bag_message' => $bag?->getMessage(),
            ];
        }

        return $found;
    }

    /** Why checkout would refuse this code to this customer, or null. */
    private function refusal(DiscountCode $record, Customer $customer, ?Branch $branch): ?DomainException
    {
        try {
            $this->check($record, $customer, $branch);

            return null;
        } catch (DomainException $e) {
            return $e;
        }
    }

    /**
     * Every rule a code must pass apart from the basket's amount: switched
     * on, within its dates, uses left overall and for this customer, the
     * customer's own if given to someone, a first order when it says so,
     * and, when a branch is given, that branch's restaurant and city.
     * Checkout (quote) and "My codes" (availableTo) both ask here, so they
     * cannot disagree.
     */
    private function check(DiscountCode $record, Customer $customer, ?Branch $branch): void
    {
        if (! $record->getAttribute('active')) {
            $this->refuse('inactive');
        }

        if ($record->getAttribute('starts_at') !== null && $record->getAttribute('starts_at')->isFuture()) {
            $this->refuse('not_started');
        }

        if ($record->getAttribute('ends_at') !== null && $record->getAttribute('ends_at')->isPast()) {
            $this->refuse('expired');
        }

        $maxTotal = $record->getAttribute('max_uses_total');
        if ($maxTotal !== null && (int) $record->getAttribute('uses_count') >= (int) $maxTotal) {
            $this->refuse('exhausted');
        }

        // Given to one customer (plan A2): nobody else may use it.
        $owner = $record->getAttribute('customer_id');
        if ($owner !== null && (int) $owner !== (int) $customer->id) {
            $this->refuse('other_customer');
        }

        if ($branch !== null) {
            $restaurantId = $record->getAttribute('restaurant_id');
            if ($restaurantId !== null && (int) $restaurantId !== (int) $branch->restaurant_id) {
                $this->refuse('wrong_restaurant');
            }

            $cityId = $record->getAttribute('city_id');
            if ($cityId !== null && (int) $cityId !== (int) $branch->getAttribute('city_id')) {
                $this->refuse('wrong_city');
            }
        }

        $used = DiscountRedemption::where('discount_code_id', $record->getKey())
            ->where('customer_id', $customer->id)
            ->where('status', 'applied')
            ->count();
        if ($used >= (int) $record->getAttribute('max_uses_per_customer')) {
            $this->refuse('already_used');
        }

        if ($record->getAttribute('first_order_only')) {
            $earlier = Order::where('customer_id', $customer->id)
                ->where('status', '!=', OrderStatus::Cancelled->value)
                ->exists();
            if ($earlier) {
                $this->refuse('first_order_only');
            }
        }
    }

    /**
     * Record the code's use on an order. Runs inside the order transaction.
     */
    public function redeem(int $codeId, Customer $customer, Order $order, int $amount): DiscountRedemption
    {
        $code = DiscountCode::query()->findOrFail($codeId);
        $orderCurrency = Currency::from((string) ($order->getAttribute('currency') ?? 'CDF'));

        DiscountCode::whereKey($codeId)->incrementEach([
            'uses_count' => 1,
            // What it gave, in the code's own currency, against its budget.
            'spent_minor' => $this->in(Money::of($amount, $orderCurrency), Currency::from((string) $code->getAttribute('currency'))),
        ]);

        // For the limits per phone and number (B4).
        $limits = app(PromoLimits::class);
        $context = RiskContext::fromRequest();
        $limits->record('discount_code', (string) $codeId, (int) $customer->id, (int) $order->id, $context, $customer->getAttribute('phone'));
        if (DiscountCode::whereKey($codeId)->value('first_order_only')) {
            $limits->record('first_order', 'any', (int) $customer->id, (int) $order->id, $context, $customer->getAttribute('phone'));
        }

        return DiscountRedemption::create([
            'discount_code_id' => $codeId,
            'customer_id' => $customer->id,
            'order_id' => $order->id,
            'amount_minor' => $amount,
            'currency' => $orderCurrency->value,
            'restaurant_share_minor' => self::restaurantShare($code, $amount),
            'status' => 'applied',
        ]);
    }

    /**
     * The restaurant's part of a discount (close-out: vouchers): none when
     * TastyLife funds the code, all of it when the restaurant does, its share
     * when the cost is shared. Only a code tied to one restaurant can be
     * restaurant-funded (checked when the code is made).
     */
    public static function restaurantShare(DiscountCode $code, int $amount): int
    {
        return match ((string) $code->getAttribute('funded_by')) {
            'restaurant' => $amount,
            'shared' => intdiv($amount * (int) $code->getAttribute('restaurant_share_bps'), 10000),
            default => 0,
        };
    }

    /**
     * Give the use back when the order is cancelled.
     */
    public function release(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $redemption = DiscountRedemption::where('order_id', $order->id)
                ->where('status', 'applied')
                ->lockForUpdate()
                ->first();

            if ($redemption === null) {
                return;
            }

            $redemption->forceFill(['status' => 'released'])->save();
            DiscountCode::whereKey($redemption->getAttribute('discount_code_id'))
                ->where('uses_count', '>', 0)
                ->decrement('uses_count');

            // The budget gets back what this order took (close-out: vouchers).
            $code = DiscountCode::query()->find($redemption->getAttribute('discount_code_id'));
            if ($code !== null) {
                $back = $this->in(
                    Money::of((int) $redemption->getAttribute('amount_minor'), Currency::from((string) $redemption->getAttribute('currency'))),
                    Currency::from((string) $code->getAttribute('currency')),
                );
                DiscountCode::whereKey($code->getKey())->update(['spent_minor' => DB::raw('greatest(0, spent_minor - '.(int) $back.')')]);
            }
        });
    }

    private function in(Money $money, Currency $currency): int
    {
        return $this->rates->convert($money, $currency)->minor;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function refuse(string $reason, array $extra = []): never
    {
        $messages = [
            'too_many_attempts' => trans_choice(
                'Too many wrong codes. Try again in :count minute.|Too many wrong codes. Try again in :count minutes.',
                (int) ($extra['retry_after_minutes'] ?? 1),
            ),
            'unknown' => __('That discount code does not exist.'),
            'inactive' => __('That discount code is no longer active.'),
            'not_started' => __('That discount code cannot be used yet.'),
            'expired' => __('That discount code has expired.'),
            'exhausted' => __('That discount code has been used up.'),
            'wrong_restaurant' => __('That discount code is for a different restaurant.'),
            'wrong_city' => __('That discount code is not valid in this city.'),
            'already_used' => __('You have already used that discount code.'),
            'other_customer' => __('That discount code belongs to another account.'),
            'first_order_only' => __('That discount code is for a first order only.'),
            'minimum_not_met' => __('Your order is below the minimum for that discount code.'),
            'too_many_orders' => __('That discount code is for newer customers.'),
            'ordered_recently' => __('That discount code is for customers who have not ordered for a while.'),
            'budget_spent' => __('That discount code has been used up.'),
        ];

        throw DomainException::of(ErrorCode::DiscountCodeInvalid, ['reason' => $reason] + $extra, $messages[$reason] ?? null);
    }
}
