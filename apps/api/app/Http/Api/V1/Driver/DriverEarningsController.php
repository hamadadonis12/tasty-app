<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Driver;

use App\Application\Cities\CityDirectory;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverEarning;
use App\Models\SettlementAdjustment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

final class DriverEarningsController extends Controller
{
    public function __construct(
        private readonly CityDirectory $cities,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'period' => ['nullable', Rule::in(['today', 'week', 'month'])],
        ]);

        $driver = $this->driver($request);

        // Days, weeks and months start at midnight in the driver's city, not
        // UTC (audit DA-13, G-117): "today" used to begin at 1 a.m. local time.
        $local = now($this->cities->timezone((int) $driver->getAttribute('city_id')));
        $since = (match ($validated['period'] ?? 'today') {
            'week' => $local->copy()->startOfWeek(),
            'month' => $local->copy()->startOfMonth(),
            default => $local->copy()->startOfDay(),
        })->utc();

        $entries = DriverEarning::where('driver_id', $driver->id)
            ->where('earned_at', '>=', $since)
            ->with('delivery.order.branch.restaurant')
            ->orderByDesc('earned_at')
            ->get();

        // Bonuses, penalties and corrections an administrator recorded for
        // this driver in the period. They are paid with the next statement,
        // so they belong in what the driver sees as earned (RM-49).
        $adjustments = SettlementAdjustment::where('party_type', 'driver')
            ->where('driver_id', $driver->id)
            ->where('created_at', '>=', $since)
            ->orderByDesc('created_at')
            ->get();

        // Francs and dollars used to be added into one figure labelled francs.
        // Each currency now has its own line, and the headline total is one
        // of them.
        $totals = $this->totals($entries, $adjustments, $this->cities->currency((int) $driver->getAttribute('city_id')));
        $main = $totals[0];

        return ApiResponse::data([
            'period' => $validated['period'] ?? 'today',
            'since' => $since->toIso8601String(),
            // The currency of total_centimes: the driver's city's (audit
            // NF-050). Any other currency has its own line in totals.
            'currency' => $main['currency'],
            'total_centimes' => $main['total_centimes'],
            // The same totals as a map, currency => total (audit NF-050).
            'total_by_currency' => array_column($totals, 'total_centimes', 'currency'),
            'delivery_count' => $entries->count(),
            'totals' => $totals,
            'entries' => $entries->map(fn (DriverEarning $e): array => [
                'id' => $e->public_id,
                'delivery_id' => $e->delivery?->public_id,
                'reference' => $e->delivery?->order?->reference,
                'restaurant' => $e->delivery?->order?->branch?->restaurant?->name,
                'amount_centimes' => $e->amount_centimes,
                'currency' => $e->currency ?? 'CDF',
                // The fee the delivery paid, as dispatch priced it. There are
                // no tips: customers cannot add one.
                'breakdown' => $e->breakdown,
                'earned_at' => $e->earned_at->toIso8601String(),
            ])->all(),
            'adjustments' => $adjustments->map(fn (SettlementAdjustment $a): array => [
                'id' => (string) $a->getAttribute('public_id'),
                // Positive is owed to the driver, negative is taken back.
                'amount_centimes' => (int) $a->getAttribute('amount_minor'),
                'currency' => (string) $a->getAttribute('currency'),
                'reason' => (string) $a->getAttribute('reason_code'),
                'reason_label' => $this->reasonLabel((string) $a->getAttribute('reason_code')),
                'created_at' => $a->getAttribute('created_at')?->toIso8601String(),
            ])->all(),
        ]);
    }

    /**
     * One line per currency, the driver's city's currency first, with
     * deliveries and adjustments kept apart. A period with nothing is one line
     * of zero in the city's currency.
     *
     * @param  Collection<int, DriverEarning>  $entries
     * @param  Collection<int, SettlementAdjustment>  $adjustments
     * @return list<array{currency: string, earned_centimes: int, adjustments_centimes: int, total_centimes: int, delivery_count: int}>
     */
    private function totals(Collection $entries, Collection $adjustments, string $first): array
    {
        $currencies = $entries->map(fn (DriverEarning $e): string => $e->currency ?? 'CDF')
            ->merge($adjustments->map(fn (SettlementAdjustment $a): string => (string) $a->getAttribute('currency')))
            ->unique()
            ->sortBy(fn (string $c): string => $c === $first ? '' : $c)
            ->values();

        if ($currencies->isEmpty()) {
            $currencies = collect([$first]);
        }

        return $currencies->map(function (string $currency) use ($entries, $adjustments): array {
            $mine = $entries->filter(fn (DriverEarning $e): bool => ($e->currency ?? 'CDF') === $currency);
            $earned = (int) $mine->sum('amount_centimes');
            $adjusted = (int) $adjustments->filter(fn (SettlementAdjustment $a): bool => $a->getAttribute('currency') === $currency)->sum('amount_minor');

            return [
                'currency' => $currency,
                'earned_centimes' => $earned,
                'adjustments_centimes' => $adjusted,
                'total_centimes' => $earned + $adjusted,
                'delivery_count' => $mine->count(),
            ];
        })->all();
    }

    private function reasonLabel(string $code): string
    {
        return match ($code) {
            'bonus' => __('Bonus'),
            'penalty' => __('Penalty'),
            'correction' => __('Correction'),
            'equipment' => __('Equipment'),
            default => __('Adjustment'),
        };
    }

    /**
     * Completed and cancelled deliveries, newest first.
     */
    public function history(Request $request): JsonResponse
    {
        $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $deliveries = Delivery::where('driver_id', $this->driver($request)->id)
            ->whereIn('stage', ['delivered', 'cancelled', 'reassigned'])
            ->with(['order.branch.restaurant', 'earning'])
            ->orderByDesc('id')
            ->paginate(min((int) $request->integer('per_page', 25), 100));

        $deliveries->setCollection($deliveries->getCollection()->map(fn (Delivery $d): array => [
            'id' => $d->public_id,
            'stage' => $d->stage->value,
            'stage_label' => $d->stage->label(),
            'restaurant' => $d->order->branch->restaurant->name,
            'branch' => $d->order->branch->name,
            'reference' => $d->order->reference,
            'delivered_at' => $d->delivered_at?->toIso8601String(),
            'payout_centimes' => $d->earning?->amount_centimes,
            'payout_currency' => $d->earning?->currency,
        ]));

        return ApiResponse::paginated($deliveries);
    }

    private function driver(Request $request): Driver
    {
        return $request->attributes->get('driver');
    }
}
