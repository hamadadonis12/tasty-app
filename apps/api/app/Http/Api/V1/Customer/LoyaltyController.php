<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Customers\LoyaltyLedger;
use App\Application\Growth\LoyaltyProgramme;
use App\Application\Growth\LoyaltyTiers;
use App\Application\Growth\OrderChallenge;
use App\Application\Growth\PlusMembership;
use App\Application\Growth\PointsExpiry;
use App\Application\Growth\RewardVouchers;
use App\Domain\Customers\GoodwillReason;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\LoyaltyEntry;
use App\Models\RewardVoucher;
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
        $rules = app(LoyaltyProgramme::class)->rules();
        $plus = app(PlusMembership::class)->current((int) $customer->id);
        $voucher = $rules['redeem']['free_delivery_voucher'];

        return ApiResponse::data([
            'points' => $balance,
            // What the points are worth, so the app does not carry its own
            // copy of the conversion rate and quietly disagree.
            'value_centimes' => $this->loyalty->centimesFor($balance),
            // Kept for older apps; the points rules' rate is in `programme`.
            'points_per_hundred_cdf' => intdiv($rules['points_per_1000_fc'], 10),
            'centimes_per_point' => $this->loyalty->centimesFor(1),
            /*
             * The points rules, for the Points page's "How to earn" and
             * "What points buy" (TastyLife Plus package). `enabled` false:
             * points are paused, neither earned nor spent. `expiry_months`
             * 0: points never expire.
             */
            'programme' => [
                'enabled' => $rules['enabled'],
                'points_per_1000_fc' => $rules['points_per_1000_fc'],
                'point_value_centimes' => $rules['point_value_centimes'],
                'plus_multiplier_percent' => $rules['plus_multiplier_percent'],
                'expiry_months' => $rules['expiry_months'],
                'max_points_per_order' => $rules['caps']['max_points_per_order'] ?: null,
                'max_share_of_food_percent' => $rules['caps']['max_share_of_food_percent'],
                'redeem_options' => [
                    ...array_map(fn (int $points): array => [
                        'kind' => 'discount',
                        'points' => $points,
                        'value_centimes' => $this->loyalty->centimesFor($points),
                    ], $rules['redeem']['quick_points']),
                    ...($voucher['enabled'] ? [[
                        'kind' => 'free_delivery_voucher',
                        'points' => $voucher['points'],
                        'valid_days' => $voucher['valid_days'],
                    ]] : []),
                ],
            ],
            // This month's order challenge: orders delivered, the milestones
            // and the next one (off unless the points rules turn it on).
            'challenge' => app(OrderChallenge::class)->progressFor($customer),
            // The on-time promise, for checkout: when an order arrives more
            // than late_minutes after its promised time, these points are
            // added by themselves. enabled false: nothing is promised.
            'on_time' => app(LoyaltyProgramme::class)->rules()['enabled'] ? app(LoyaltyProgramme::class)->rules()['on_time'] : ['enabled' => false, 'late_minutes' => 15, 'points' => 0],
            // Points that run out within the next weeks, and the first date.
            'expiring_soon' => app(PointsExpiry::class)->soonFor($customer),
            // Free-delivery vouchers bought with points, not used yet.
            'vouchers' => app(RewardVouchers::class)->availableFor((int) $customer->id)
                ->map(fn (RewardVoucher $v): array => ['id' => $v->public_id, 'kind' => $v->kind, 'expires_at' => $v->expires_at->toIso8601String()])
                ->values()->all(),
            // TastyLife Plus, for the badge: on, and until when.
            'plus' => [
                'member' => $plus !== null,
                'ends_at' => $plus?->ends_at?->toIso8601String(),
            ],
            // The tier the last twelve months of earning put them in
            // (audit G-127).
            'tier' => app(LoyaltyTiers::class)->tierFor($customer),
            'next_tier' => app(LoyaltyTiers::class)->nextTierFor($customer),
        ]);
    }

    /** Buy a free-delivery voucher with points (points rules, "What points buy"). */
    public function buyVoucher(Request $request): JsonResponse
    {
        $request->validate(['option' => ['required', 'in:free_delivery_voucher']]);
        $voucher = app(RewardVouchers::class)->buy($this->customer($request));

        return ApiResponse::data([
            'id' => $voucher->public_id,
            'kind' => $voucher->kind,
            'points_spent' => $voucher->points_spent,
            'expires_at' => $voucher->expires_at->toIso8601String(),
        ], status: 201);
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
                $entry->note === RewardVouchers::LEDGER_NOTE => __('Free-delivery voucher'),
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
            // Points that ran out (points rules, expiry).
            'expired' => __('Points expired'),
            default => null,
        };
    }
}
