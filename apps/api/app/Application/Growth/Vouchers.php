<?php

declare(strict_types=1);

namespace App\Application\Growth;

use App\Application\Audit\AuditLogger;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\DiscountCode;
use App\Models\User;
use App\Models\VoucherBatch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Vouchers (close-out: vouchers and promotions).
 *
 * A voucher is a discount code with more control: a budget (the most money it
 * may give away), who pays for it (TastyLife, the restaurant, or shared),
 * and who may use it (at most N earlier orders; or no order for N days). A
 * batch is many single-use codes made at once with one set of rules, for a
 * flyer or a partner: each code works once, for one customer.
 *
 * Checkout applies every rule (DiscountCodes::quote); this class makes the
 * codes and reports how they did.
 */
final class Vouchers
{
    /** The most codes one batch may hold. */
    public const MAX_BATCH = 20000;

    /** Letters and digits that cannot be mistaken for each other when read aloud or typed. */
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const CODE_LENGTH = 8;

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * The columns every code of a voucher shares, from validated input.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    public static function columns(array $rules, ?int $restaurantId, ?int $cityId): array
    {
        $funding = (string) ($rules['funded_by'] ?? 'platform');

        if ($funding !== 'platform' && $restaurantId === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'funded_by' => [__('Only a code for one restaurant can be paid for by that restaurant.')],
            ]);
        }

        return [
            'kind' => $rules['kind'],
            'percent_bps' => $rules['kind'] === 'percent' ? (int) $rules['percent_bps'] : 0,
            'amount_minor' => $rules['kind'] === 'fixed' ? (int) $rules['amount_minor'] : 0,
            'currency' => $rules['currency'],
            'min_subtotal_minor' => (int) ($rules['min_subtotal_minor'] ?? 0),
            'max_discount_minor' => $rules['max_discount_minor'] ?? null,
            'starts_at' => $rules['starts_at'],
            'ends_at' => $rules['ends_at'] ?? null,
            'first_order_only' => (bool) ($rules['first_order_only'] ?? false),
            'max_previous_orders' => $rules['max_previous_orders'] ?? null,
            'lapsed_days' => $rules['lapsed_days'] ?? null,
            'budget_minor' => $rules['budget_minor'] ?? null,
            'funded_by' => $funding,
            'restaurant_share_bps' => match ($funding) {
                'restaurant' => 10000,
                'shared' => (int) ($rules['restaurant_share_bps'] ?? 5000),
                default => 0,
            },
            'restaurant_id' => $restaurantId,
            'city_id' => $cityId,
        ];
    }

    /**
     * Make a batch of single-use codes. All of them or none.
     *
     * @param  array<string, mixed>  $columns  from columns()
     */
    public function makeBatch(string $name, string $prefix, int $quantity, array $columns, User $actor): VoucherBatch
    {
        if ($quantity < 1 || $quantity > self::MAX_BATCH) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['quantity' => [__('A batch holds between 1 and :max codes.', ['max' => self::MAX_BATCH])]]);
        }

        $prefix = DiscountCodes::normalise($prefix);

        return DB::transaction(function () use ($name, $prefix, $quantity, $columns, $actor): VoucherBatch {
            $batch = VoucherBatch::create([
                'name' => $name,
                'prefix' => $prefix,
                'quantity' => $quantity,
                'created_by' => $actor->getKey(),
            ]);

            $now = now();
            $made = 0;
            // A code already taken is skipped and another drawn; with 32^8
            // possible codes, a second round is rare and a third rarer still.
            for ($round = 0; $made < $quantity && $round < 10; $round++) {
                foreach (array_chunk(range(1, $quantity - $made), 500) as $chunk) {
                    $rows = array_map(fn (): array => $columns + [
                        'public_id' => (string) Str::uuid(),
                        'code' => $prefix.$this->randomCode(),
                        'voucher_batch_id' => $batch->getKey(),
                        // Single use: once in total, once per customer.
                        'max_uses_total' => 1,
                        'max_uses_per_customer' => 1,
                        'active' => true,
                        'created_by' => $actor->getKey(),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ], $chunk);

                    $made += DiscountCode::query()->insertOrIgnore($rows);
                }
            }

            if ($made !== $quantity) {
                throw new \RuntimeException('Could not make enough distinct voucher codes.');
            }

            $this->audit->record('voucher_batch.created', $batch, $actor, null, null, [
                'quantity' => $quantity,
                'prefix' => $prefix,
                'funded_by' => $columns['funded_by'],
                'budget_minor' => $columns['budget_minor'],
            ]);

            return $batch;
        });
    }

    /** Switch every unused code of a batch off (used ones are history). */
    public function closeBatch(VoucherBatch $batch, User $actor, string $reason): int
    {
        $closed = DiscountCode::query()->where('voucher_batch_id', $batch->getKey())->where('active', true)->update(['active' => false, 'updated_at' => now()]);
        $this->audit->record('voucher_batch.closed', $batch, $actor, $reason, null, ['codes_switched_off' => $closed]);

        return $closed;
    }

    /**
     * How codes did: uses, discounts given (by currency), who paid, the
     * customers reached and, for batches, how many codes were used.
     *
     * @param  list<int>  $codeIds
     * @return array{codes: int, codes_used: int, uses: int, released: int, customers: int, given: list<array{currency: string, discount_minor: int, restaurant_minor: int, tastylife_minor: int}>}
     */
    public function performance(array $codeIds): array
    {
        if ($codeIds === []) {
            return ['codes' => 0, 'codes_used' => 0, 'uses' => 0, 'released' => 0, 'customers' => 0, 'given' => []];
        }

        $base = fn () => DB::table('discount_redemptions')->whereIn('discount_code_id', $codeIds);

        $given = $base()->where('status', 'applied')
            ->groupBy('currency')->orderBy('currency')
            ->selectRaw('currency, sum(amount_minor) as discount_minor, sum(restaurant_share_minor) as restaurant_minor')
            ->get()
            ->map(fn (object $r): array => [
                'currency' => (string) $r->currency,
                'discount_minor' => (int) $r->discount_minor,
                'restaurant_minor' => (int) $r->restaurant_minor,
                'tastylife_minor' => (int) $r->discount_minor - (int) $r->restaurant_minor,
            ])->values()->all();

        return [
            'codes' => count($codeIds),
            'codes_used' => (int) $base()->where('status', 'applied')->distinct()->count('discount_code_id'),
            'uses' => (int) $base()->where('status', 'applied')->count(),
            'released' => (int) $base()->where('status', 'released')->count(),
            'customers' => (int) $base()->where('status', 'applied')->distinct()->count('customer_id'),
            'given' => $given,
        ];
    }

    private function randomCode(): string
    {
        $code = '';
        for ($i = 0; $i < self::CODE_LENGTH; $i++) {
            $code .= self::ALPHABET[random_int(0, strlen(self::ALPHABET) - 1)];
        }

        return $code;
    }
}
