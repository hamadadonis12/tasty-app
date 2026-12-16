<?php

declare(strict_types=1);

namespace App\Application\Growth;

use App\Models\Customer;
use App\Models\LoyaltyEntry;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Points that run out (points rules, "expiry").
 *
 * With an expiry of N months, each line that added points expires N months
 * after it was added, for whatever of it is still unspent. Spending (and a
 * past expiry) uses the oldest points first, so a customer always spends the
 * points closest to running out. Nothing expires while the rule is 0
 * (never), the default.
 *
 * The ledger stays the single truth: an expiry is a line of its own
 * ("expired", negative), written by loyalty:expire-points, and the balance
 * is still the sum of the lines.
 */
final class PointsExpiry
{
    public function __construct(private readonly LoyaltyProgramme $programme) {}

    /**
     * The customer's unspent points, oldest first, with when each runs out.
     *
     * @return list<array{points: int, expires_at: CarbonImmutable}>
     */
    public function lots(int $customerId, ?int $months = null): array
    {
        $months ??= $this->programme->rules()['expiry_months'];
        if ($months <= 0) {
            return [];
        }

        $entries = LoyaltyEntry::query()->where('customer_id', $customerId)
            ->orderBy('occurred_at')->orderBy('id')
            ->get(['points', 'occurred_at']);

        /** @var list<array{points: int, expires_at: CarbonImmutable}> $lots */
        $lots = [];
        foreach ($entries as $entry) {
            $points = (int) $entry->points;
            if ($points > 0) {
                $lots[] = ['points' => $points, 'expires_at' => CarbonImmutable::instance($entry->occurred_at)->addMonths($months)];

                continue;
            }

            // A spend or an expiry takes from the oldest points still there.
            $take = -$points;
            foreach ($lots as $i => $lot) {
                if ($take <= 0) {
                    break;
                }
                $used = min($lot['points'], $take);
                $lots[$i]['points'] -= $used;
                $take -= $used;
            }
            $lots = array_values(array_filter($lots, fn (array $lot): bool => $lot['points'] > 0));
        }

        return $lots;
    }

    /**
     * The points that run out within the warning days, and the first date.
     *
     * @return array{points: int, first_on: ?string}
     */
    public function soonFor(Customer $customer, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $rules = $this->programme->rules();
        $until = $now->addDays($rules['expiry_warning_days']);
        $points = 0;
        $first = null;

        foreach ($this->lots((int) $customer->id, $rules['expiry_months']) as $lot) {
            if ($lot['expires_at']->greaterThan($now) && $lot['expires_at']->lessThanOrEqualTo($until)) {
                $points += $lot['points'];
                $first ??= $lot['expires_at'];
            }
        }

        return ['points' => $points, 'first_on' => $first?->toIso8601String()];
    }

    /** Write the expiry lines that are due. Returns the points expired. */
    public function expireDue(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $months = $this->programme->rules()['expiry_months'];
        if ($months <= 0) {
            return 0;
        }

        $total = 0;
        // Only customers with points older than the expiry can have any due.
        $customers = LoyaltyEntry::query()->where('points', '>', 0)
            ->where('occurred_at', '<=', $now->subMonths($months))
            ->distinct()->pluck('customer_id');

        foreach ($customers as $customerId) {
            $total += DB::transaction(function () use ($customerId, $months, $now): int {
                DB::table('customers')->where('id', $customerId)->lockForUpdate()->first();
                $due = 0;
                foreach ($this->lots((int) $customerId, $months) as $lot) {
                    if ($lot['expires_at']->lessThanOrEqualTo($now)) {
                        $due += $lot['points'];
                    }
                }

                if ($due > 0) {
                    LoyaltyEntry::query()->create([
                        'customer_id' => $customerId,
                        'reason' => 'expired',
                        'points' => -$due,
                        'note' => null,
                        'occurred_at' => $now,
                    ]);
                }

                return $due;
            });
        }

        return $total;
    }
}
