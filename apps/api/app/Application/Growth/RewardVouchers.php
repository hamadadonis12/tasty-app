<?php

declare(strict_types=1);

namespace App\Application\Growth;

use App\Application\Customers\LoyaltyLedger;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Customer;
use App\Models\RewardVoucher;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Free-delivery vouchers bought with points (points rules, "What points
 * buy").
 *
 * The points are spent when the voucher is bought, as a ledger line of
 * their own. The voucher is then used by itself on the customer's next
 * delivery that still has a delivery fee after the restaurant's offer and
 * Plus - checkout shows it as its own line - and a cancelled order gives it
 * back (until it expires). TastyLife pays for it, never the restaurant.
 */
final class RewardVouchers
{
    /** The ledger note of the points spent on a voucher; worded when read. */
    public const LEDGER_NOTE = 'free_delivery_voucher';

    public function __construct(
        private readonly LoyaltyProgramme $programme,
        private readonly LoyaltyLedger $ledger,
    ) {}

    public function buy(Customer $customer): RewardVoucher
    {
        $rules = $this->programme->rules();
        $offer = $rules['redeem']['free_delivery_voucher'];

        if (! $rules['enabled'] || ! $offer['enabled']) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'option' => [__('Free-delivery vouchers are not offered right now.')],
            ]);
        }

        return DB::transaction(function () use ($customer, $offer): RewardVoucher {
            // The ledger takes the customer's lock and refuses a spend the
            // balance cannot cover.
            $this->ledger->redeem($customer, $offer['points'], null, self::LEDGER_NOTE);

            return RewardVoucher::query()->create([
                'customer_id' => $customer->id,
                'kind' => RewardVoucher::FREE_DELIVERY,
                'points_spent' => $offer['points'],
                'status' => RewardVoucher::AVAILABLE,
                'expires_at' => now()->addDays($offer['valid_days']),
            ]);
        });
    }

    /** @return Collection<int, RewardVoucher> */
    public function availableFor(int $customerId): Collection
    {
        return RewardVoucher::query()
            ->where('customer_id', $customerId)
            ->where('status', RewardVoucher::AVAILABLE)
            ->where('expires_at', '>', now())
            ->orderBy('expires_at')
            ->get();
    }

    /** The voucher an order would use: the one that runs out first. */
    public function next(int $customerId, bool $lock = false): ?RewardVoucher
    {
        $query = RewardVoucher::query()
            ->where('customer_id', $customerId)
            ->where('status', RewardVoucher::AVAILABLE)
            ->where('expires_at', '>', now())
            ->orderBy('expires_at')
            ->orderBy('id');

        return ($lock ? $query->lockForUpdate() : $query)->first();
    }

    public function use(RewardVoucher $voucher, int $orderId, int $amountMinor, string $currency): void
    {
        $voucher->forceFill([
            'status' => RewardVoucher::USED,
            'order_id' => $orderId,
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'used_at' => now(),
        ])->save();
    }

    /** The order did not happen: the voucher can be used again, if still in date. */
    public function giveBack(int $orderId): void
    {
        foreach (RewardVoucher::query()->where('order_id', $orderId)->where('status', RewardVoucher::USED)->lockForUpdate()->get() as $voucher) {
            $voucher->forceFill([
                'status' => $voucher->expires_at->isFuture() ? RewardVoucher::AVAILABLE : RewardVoucher::EXPIRED,
                'order_id' => null,
                'amount_minor' => null,
                'currency' => null,
                'used_at' => null,
            ])->save();
        }
    }

    /** Vouchers past their date. */
    public function expireDue(): int
    {
        return RewardVoucher::query()
            ->where('status', RewardVoucher::AVAILABLE)
            ->where('expires_at', '<=', now())
            ->update(['status' => RewardVoucher::EXPIRED, 'updated_at' => now()]);
    }
}
