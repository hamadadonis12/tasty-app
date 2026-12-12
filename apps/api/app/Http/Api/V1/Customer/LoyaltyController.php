<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Customers\LoyaltyLedger;
use App\Application\Growth\LoyaltyTiers;
use App\Domain\Customers\GoodwillReason;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\LoyaltyEntry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The customer's own points.
 *
 * The balance is the sum of the ledger, computed on read, never a stored
 * number that can drift from the entries that explain it. A customer asking
 * "why do I have this many points" can be answered from the same rows the
 * balance was built from.
 */
final class LoyaltyController extends Controller
{
    use ResolvesCustomer;

    public function __construct(private readonly LoyaltyLedger $loyalty) {}

    public function show(Request $request): JsonResponse
    {
        $customer = $this->customer($request);
        $balance = $this->loyalty->balanceFor($customer);

        return ApiResponse::data([
            'points' => $balance,
            // What the points are worth, so the app does not carry its own
            // copy of the conversion rate and quietly disagree.
            'value_centimes' => $this->loyalty->centimesFor($balance),
            'points_per_hundred_cdf' => 1,
            'centimes_per_point' => $this->loyalty->centimesFor(1),
            // The tier the last twelve months of earning put them in
            // (audit G-127).
            'tier' => app(LoyaltyTiers::class)->tierFor($customer),
            'next_tier' => app(LoyaltyTiers::class)->nextTierFor($customer),
        ]);
    }

    public function ledger(Request $request): JsonResponse
    {
        $request->validate([
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $entries = LoyaltyEntry::where('customer_id', $this->customer($request)->id)
            ->with('order:id,public_id,reference')
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate((int) $request->integer('per_page', 20));

        $entries->setCollection($entries->getCollection()->map(fn (LoyaltyEntry $entry): array => $this->entry($entry)));

        return ApiResponse::data($entries);
    }

    /** @return array<string, mixed> */
    private function entry(LoyaltyEntry $entry): array
    {
        $reference = $entry->getRelationValue('order')?->getAttribute('reference');
        $goodwill = $entry->reason === 'goodwill' ? GoodwillReason::tryFrom((string) $entry->getAttribute('goodwill_reason')) : null;

        return [
            'id' => $entry->public_id,
            'reason' => $entry->reason,
            'points' => $entry->points,
            /**
             * Why support gave goodwill points (plan S5): `late_order`,
             * `missing_item`, `wrong_item`, `quality` or `other`. Null on
             * every other line, and on goodwill given before the reason was
             * recorded.
             *
             * @var 'late_order'|'missing_item'|'wrong_item'|'quality'|'other'|null
             */
            'goodwill_reason' => $goodwill?->value,
            // The administrator's own note when there is one; otherwise
            // the reason, worded now in the reader's language (NF-054).
            // A goodwill gift's note is support's internal reason (G-129):
            // the customer is told the reason as a credit ("Late order
            // credit", plan S5), or only that it is a gift when the line is
            // older than the reason. A partial give-back (an item taken off)
            // is a code, not a sentence (PR #50 review).
            'note' => match (true) {
                $goodwill !== null => $goodwill->customerLabel(),
                $entry->reason === 'goodwill' => $this->describe('goodwill', null),
                $entry->note === LoyaltyLedger::PARTIAL_RETURN_NOTE => __('Returned from order :reference: an item was taken off', ['reference' => (string) $reference]),
                default => $entry->note ?? $this->describe((string) $entry->reason, $reference === null ? null : (string) $reference),
            },
            'order_reference' => $reference,
            'occurred_at' => $entry->occurred_at->toIso8601String(),
        ];
    }

    private function describe(string $reason, ?string $reference): ?string
    {
        return match ($reason) {
            'earned' => __('Delivered order :reference', ['reference' => (string) $reference]),
            'redeemed' => __('Used on order :reference', ['reference' => (string) $reference]),
            'reversed' => __('Returned from cancelled order :reference', ['reference' => (string) $reference]),
            'referral' => __('A friend you invited received their first order'),
            'goodwill' => __('A gift from TastyLife'),
            // A problem with an order settled automatically (package "After ordering").
            'compensation' => __('Made good for a problem with order :reference', ['reference' => (string) $reference]),
            default => null,
        };
    }
}
