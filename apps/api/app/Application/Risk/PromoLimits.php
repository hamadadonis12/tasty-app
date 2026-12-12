<?php

declare(strict_types=1);

namespace App\Application\Risk;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Events\OrderCancelled;
use App\Support\Security\BlindIndex;
use Illuminate\Support\Facades\DB;

/**
 * Promotion limits per phone, per phone number and per mobile-money number
 * (enterprise gaps B4).
 *
 * A code's own limits ("once per customer", "first order only") count per
 * account, so a second account on the same phone used to get the offer
 * again. These count the different accounts that got the same promotion:
 *
 * - from one phone (the app's install id);
 * - with one phone number (an account deleted and opened again with the
 *   same number);
 * - paid from one mobile-money number.
 *
 * The limits are set per kind on the risk page (config/risk.php,
 * "promo_limits"): discount_code (the same code), first_order (any
 * first-order code), referral (being referred). Vouchers have a kind
 * reserved for when they arrive. A use on an order that is cancelled is
 * given back, as the code's own use is.
 */
final class PromoLimits
{
    public const KINDS = ['discount_code', 'first_order', 'referral', 'voucher'];

    public function __construct(private readonly RiskRules $rules) {}

    /**
     * Refuse when another account already used up this promotion from this
     * phone or number. Called when the cart is priced and again when the
     * order is placed.
     */
    public function check(string $kind, string $key, int $customerId, RiskContext $context, ?string $phone): void
    {
        $limits = $this->limits($kind);

        if ($limits === null) {
            return;
        }

        $reason = match (true) {
            $this->overLimit($kind, $key, $customerId, 'install_id', $context->installId === null ? [] : [$context->installId], $limits['accounts_per_device']) => 'device_limit',
            $this->overLimit($kind, $key, $customerId, 'phone_hash', $phone === null ? [] : BlindIndex::phoneCandidates($phone), $limits['accounts_per_phone']) => 'phone_limit',
            default => null,
        };

        if ($reason !== null) {
            $this->refuse($kind, $reason);
        }
    }

    /**
     * A new customer entering a friend's code: the promotion limits for
     * referrals, and never a code from an account used on the same phone
     * (one person referring themselves).
     */
    public function checkReferral(int $refereeCustomerId, ?int $refereeUserId, ?int $referrerUserId, RiskContext $context, ?string $phone): void
    {
        if ($this->limits('referral') !== null && $refereeUserId !== null && $referrerUserId !== null
            && $this->rules->sharedInstall($refereeUserId, $referrerUserId)) {
            $this->refuse('referral', 'same_device');
        }

        $this->check('referral', 'any', $refereeCustomerId, $context, $phone);
    }

    /** Write down a use, inside the order's (or the referral's) transaction. */
    public function record(string $kind, string $key, int $customerId, ?int $orderId, RiskContext $context, ?string $phone): void
    {
        DB::table('promo_uses')->insert([
            'kind' => $kind,
            'promo_key' => $key,
            'customer_id' => $customerId,
            'order_id' => $orderId,
            'install_id' => $context->installId,
            'phone_hash' => BlindIndex::phone($phone),
            'status' => 'applied',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * A payment is about to be asked of a mobile-money number: refused when
     * that number already paid for the same promotion on other accounts up
     * to the limit. Otherwise the number is written on the order's uses.
     * Runs before the payment is created.
     */
    public function paymentStarting(int $orderId, int $customerId, string $payerPhone): void
    {
        $hashes = BlindIndex::phoneCandidates($payerPhone);
        $uses = DB::table('promo_uses')->where('order_id', $orderId)->where('status', 'applied')->get(['id', 'kind', 'promo_key']);

        foreach ($uses as $use) {
            $limits = $this->limits((string) $use->kind);

            if ($limits !== null && $this->overLimit((string) $use->kind, (string) $use->promo_key, $customerId, 'payment_hash', $hashes, $limits['accounts_per_payment'])) {
                throw DomainException::of(ErrorCode::PaymentNotPossible, ['hint' => 'promo_payment_limit'],
                    __('This mobile money number was already used for this offer on another account. Pay with another number.'));
            }
        }

        if ($uses->isNotEmpty()) {
            DB::table('promo_uses')->whereIn('id', $uses->pluck('id'))->update(['payment_hash' => BlindIndex::phone($payerPhone), 'updated_at' => now()]);
        }
    }

    /** An order was cancelled: its promotions are given back. */
    public function orderCancelled(OrderCancelled $event): void
    {
        DB::table('promo_uses')->where('order_id', $event->orderId)->where('status', 'applied')
            ->update(['status' => 'released', 'updated_at' => now()]);
    }

    /**
     * @param  list<string>  $values
     */
    private function overLimit(string $kind, string $key, int $customerId, string $column, array $values, int $limit): bool
    {
        if ($limit <= 0 || $values === []) {
            return false;
        }

        $others = DB::table('promo_uses')
            ->where('kind', $kind)
            ->where('promo_key', $key)
            ->where('status', 'applied')
            ->whereIn($column, $values)
            ->where('customer_id', '!=', $customerId)
            ->distinct()
            ->count('customer_id');

        return $others >= $limit;
    }

    /** @return array{accounts_per_device: int, accounts_per_phone: int, accounts_per_payment: int}|null */
    private function limits(string $kind): ?array
    {
        $limits = $this->rules->thresholds()['promo_limits'][$kind] ?? null;

        if (! is_array($limits) || ! ($limits['enabled'] ?? false)) {
            return null;
        }

        return [
            'accounts_per_device' => (int) ($limits['accounts_per_device'] ?? 0),
            'accounts_per_phone' => (int) ($limits['accounts_per_phone'] ?? 0),
            'accounts_per_payment' => (int) ($limits['accounts_per_payment'] ?? 0),
        ];
    }

    private function refuse(string $kind, string $reason): never
    {
        if ($kind === 'referral') {
            throw DomainException::of(ErrorCode::ReferralNotAllowed, ['reason' => $reason], $reason === 'same_device'
                ? __('A referral code cannot be used on the phone of the account that shared it.')
                : __('A referral has already been used from this phone or number.'));
        }

        throw DomainException::of(ErrorCode::DiscountCodeInvalid, ['reason' => $reason], match ($reason) {
            'device_limit' => __('This offer was already used on this phone by another account.'),
            default => __('This offer was already used with this phone number by another account.'),
        });
    }
}
