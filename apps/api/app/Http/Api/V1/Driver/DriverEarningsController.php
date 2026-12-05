<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Driver;

use App\Application\Cities\CityDirectory;
use App\Application\Earnings\EarningsLedger;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\DriverEarning;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class DriverEarningsController extends Controller
{
    public function __construct(
        private readonly EarningsLedger $ledger,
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
            ->orderByDesc('earned_at')
            ->get();

        /*
         * A driver is paid in each order's currency (audit NF-050). The
         * headline total is in their city's currency; anything earned in
         * another is listed apart and never added to it.
         */
        $currency = $this->cities->currency((int) $driver->getAttribute('city_id'));

        return ApiResponse::data([
            'period' => $validated['period'] ?? 'today',
            'since' => $since->toIso8601String(),
            'total_centimes' => $this->ledger->totalForDriver($driver->id, $since, $currency),
            'currency' => $currency,
            'total_by_currency' => $this->ledger->totalsByCurrency($driver->id, $since),
            'delivery_count' => $entries->count(),
            'entries' => $entries->map(fn (DriverEarning $e): array => [
                'id' => $e->public_id,
                'amount_centimes' => $e->amount_centimes,
                'currency' => (string) $e->getAttribute('currency'),
                'breakdown' => $e->breakdown,
                'earned_at' => $e->earned_at->toIso8601String(),
            ])->all(),
        ]);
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
            'payout_currency' => $d->earning === null ? null : (string) $d->earning->getAttribute('currency'),
        ]));

        return ApiResponse::paginated($deliveries);
    }

    private function driver(Request $request): Driver
    {
        return $request->attributes->get('driver');
    }
}
