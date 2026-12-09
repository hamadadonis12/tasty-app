<?php

declare(strict_types=1);

namespace App\Application\Customers;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\OrderQuote;

/**
 * Price quotes that hold for a few minutes (audit G-119).
 *
 * Checkout shows a total; the customer reads it, chooses how to pay and taps
 * Confirm. Before this, Confirm priced the cart again from scratch, so a fee
 * rule or tax rate changed in between was charged without the customer ever
 * seeing it. Now the cart endpoint hands back a quote id with an expiry, and
 * placing the order with that id:
 *
 * - charges exactly the quoted fees and tax, whatever the rules say now;
 * - refuses with MENU_CHANGED if a price or option on the menu changed,
 *   because the restaurant's own prices are not ours to hold;
 * - refuses with QUOTE_EXPIRED once the lock has run out.
 *
 * Both refusals carry a fresh quote, so the app can show the new total and
 * ask again in one step. Stock, opening hours and coverage are always checked
 * again at placement: a quote holds a price, not the last portion.
 */
final class QuoteBook
{
    /**
     * Hold a priced cart, if it can be ordered as priced.
     *
     * @param  array<int, array<string, mixed>>  $lines
     * @param  array<string, mixed>  $validated  CartValidator::validate()'s answer
     */
    public function issue(?Customer $customer, Branch $branch, array $lines, array $validated): ?OrderQuote
    {
        // A cart with something to review is not a price anyone agreed to.
        if ($validated['orderable'] !== true) {
            return null;
        }

        return OrderQuote::create([
            'customer_id' => $customer?->id,
            'branch_id' => $branch->id,
            'fulfilment' => $validated['fulfilment'],
            'dropoff_cell' => $validated['dropoff_cell'],
            'cart_hash' => self::cartHash($lines),
            'menu_hash' => $validated['menu_hash'],
            'pricing' => self::pricingOf($validated),
            'total_centimes' => $validated['total_centimes'],
            'expires_at' => now()->addMinutes(self::lockMinutes()),
        ]);
    }

    /**
     * The quote a placement names, checked against what is being placed.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function claimable(string $quoteId, Customer $customer, Branch $branch, array $lines, string $fulfilment, ?string $dropoffCell): OrderQuote
    {
        $quote = OrderQuote::query()
            ->where('public_id', $quoteId)
            ->where(fn ($q) => $q->whereNull('customer_id')->orWhere('customer_id', $customer->id))
            ->lockForUpdate()
            ->first();

        if ($quote === null) {
            throw DomainException::of(ErrorCode::QuoteExpired, [
                'hint' => 'quote_unknown',
            ], __('This price has expired. Check the new total before confirming.'));
        }

        // A quote for a different basket, branch or address is not a quote
        // for this order. The app never sends one; refusing plainly keeps a
        // tampered request from borrowing a cheaper quote.
        if ($quote->branch_id !== $branch->id
            || $quote->fulfilment !== $fulfilment
            || $quote->cart_hash !== self::cartHash($lines)
            || ($fulfilment !== CartValidator::PICKUP && $quote->dropoff_cell !== $dropoffCell)) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'quote_id' => [__('This price was for a different basket or address. Check the new total before confirming.')],
            ]);
        }

        if ($quote->order_id !== null) {
            throw DomainException::of(ErrorCode::QuoteExpired, [
                'hint' => 'quote_used',
            ], __('This price was already used for an order.'));
        }

        return $quote;
    }

    /** A quote is used once, by the customer who placed it. */
    public function markUsed(OrderQuote $quote, int $orderId, int $customerId): void
    {
        $quote->forceFill(['order_id' => $orderId, 'customer_id' => $customerId])->save();
    }

    /**
     * The money parts of a validation, as a quote stores them.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    public static function pricingOf(array $validated): array
    {
        return [
            // The money every amount here is in (audit G-40): a quote is
            // never honoured for an order in another currency.
            'currency' => (string) ($validated['currency'] ?? 'CDF'),
            'subtotal_centimes' => (int) $validated['subtotal_centimes'],
            'delivery_fee_centimes' => (int) $validated['delivery_fee_centimes'],
            'small_order_fee_centimes' => (int) $validated['small_order_fee_centimes'],
            // The busy-time fee the customer was shown (tracker G-124): held
            // with the rest, even if the rush ends before they confirm.
            'busy_fee_centimes' => (int) ($validated['busy_fee_centimes'] ?? 0),
            'busy_fee_driver_share_centimes' => (int) ($validated['busy_fee_driver_share_centimes'] ?? 0),
            'busy_fee_rule_id' => $validated['busy_fee_rule_id'] ?? null,
            'busy_fee_reason' => $validated['busy_fee_reason'] ?? null,
            'tax' => $validated['tax'],
            'total_centimes' => (int) $validated['total_centimes'],
        ];
    }

    /**
     * What was asked for, independent of order and of how the app spelled it.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    public static function cartHash(array $lines): string
    {
        $normal = array_map(function (array $line): array {
            $modifiers = array_map('strval', (array) ($line['modifier_ids'] ?? []));
            sort($modifiers);

            return [
                (string) ($line['item_id'] ?? ''),
                // A meal deal is its own line (audit G-125).
                (string) ($line['combo_id'] ?? ''),
                (int) ($line['quantity'] ?? 1),
                $modifiers,
                trim((string) ($line['notes'] ?? '')),
            ];
        }, $lines);

        usort($normal, fn (array $a, array $b): int => strcmp((string) json_encode($a), (string) json_encode($b)));

        return hash('sha256', (string) json_encode($normal));
    }

    public static function lockMinutes(): int
    {
        return max(1, (int) config('orders.quote_lock_minutes', 10));
    }

    /** Quotes nobody used, kept a day for support questions, then removed. */
    public function prune(): int
    {
        return OrderQuote::query()
            ->whereNull('order_id')
            ->where('expires_at', '<', now()->subDay())
            ->delete();
    }
}
