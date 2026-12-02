<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Customers\LoyaltyLedger;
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

        $entries->setCollection($entries->getCollection()->map(fn (LoyaltyEntry $entry): array => [
            'id' => $entry->public_id,
            'reason' => $entry->reason,
            'points' => $entry->points,
            'note' => $entry->note,
            'order_reference' => $entry->order?->reference,
            'occurred_at' => $entry->occurred_at->toIso8601String(),
        ]));

        return ApiResponse::data($entries);
    }
}
