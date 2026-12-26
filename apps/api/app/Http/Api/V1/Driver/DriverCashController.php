<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Driver;

use App\Application\Cities\CashLimits;
use App\Application\Cities\CityDirectory;
use App\Domain\Deliveries\DriverCash;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The cash the driver holds for TastyLife against their city's limit
 * (enterprise gaps B2), for the "Hand in cash" banner in the driver app:
 * how much, how close to the limit, whether cash orders are paused, and
 * where and how to hand it in.
 */
final class DriverCashController extends Controller
{
    public function __construct(
        private readonly DriverCash $cash,
        private readonly CashLimits $limits,
        private readonly CityDirectory $cities,
    ) {}

    public function show(Request $request): JsonResponse
    {
        /** @var Driver $driver */
        $driver = $request->attributes->get('driver');
        $cityId = (int) $driver->getAttribute('city_id');
        $held = $this->cash->heldBy((int) $driver->getKey());
        $status = $this->limits->assess($cityId, $held);
        $city = $this->cities->find($cityId);
        $note = $city->getAttribute('cash_hand_in_note');
        $fleet = $driver->getAttribute('fleet_partner_id') === null ? null : $driver->fleetPartner;

        return ApiResponse::data($status + [
            // Over the limit: no cash orders until cash is handed in.
            'cash_orders_paused' => $status['level'] === CashLimits::OVER,
            // How much of the limit is used, 0 to 100, for a progress bar.
            'used_percent' => $status['limit_minor'] === null ? null
                : min(100, (int) floor($status['held_minor'] * 100 / max(1, $status['limit_minor']))),
            // Every currency held, as the ledger has it.
            'held' => array_map(
                fn (string $currency, int $minor): array => ['currency' => $currency, 'held_minor' => $minor],
                array_keys($held),
                array_values($held),
            ),
            'hand_in' => $fleet === null ? [
                // Where and when, as the city's administrators wrote it.
                'to' => 'tastylife',
                'note' => is_string($note) && trim($note) !== '' ? $note : null,
                'how' => __('Bring the cash to a TastyLife agent. The agent counts it and records it in the app, and your balance goes down at once.'),
                'support_phone' => $city->getAttribute('support_phone'),
                'support_whatsapp' => $city->getAttribute('support_whatsapp'),
                'company' => null,
            ] : [
                // A delivery company's driver hands cash to the company (portal redesign).
                'to' => 'company',
                'note' => null,
                'how' => __('Bring the cash to :fleet. They count it and record it, and your balance goes down at once.', ['fleet' => (string) $fleet->getAttribute('name')]),
                'support_phone' => $fleet->getAttribute('contact_phone'),
                'support_whatsapp' => null,
                'company' => ['name' => (string) $fleet->getAttribute('name'), 'phone' => $fleet->getAttribute('contact_phone')],
            ],
            // The latest hand-ins the driver made, so they see each one was recorded.
            'recent_hand_ins' => $this->cash->recentHandIns((int) $driver->getKey()),
        ]);
    }
}
