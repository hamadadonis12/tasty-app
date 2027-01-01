<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Resources;

use App\Application\Drivers\DocumentExpiry;
use App\Application\Drivers\DriverAgreements;
use App\Application\Drivers\DriverPhoto;
use App\Application\Drivers\PayoutAccounts;
use App\Models\Driver;

/**
 * The driver's own profile.
 *
 * Built by naming every field rather than serialising the model, so a column
 * added later cannot appear in the API by accident. That matters most for the
 * driver tables, which hold identity documents and location history.
 */
final class DriverResource
{
    public static function make(Driver $driver): array
    {
        $location = $driver->currentLocation;
        $agreements = app(DriverAgreements::class);

        return [
            'id' => $driver->public_id,
            'name' => $driver->user->name,
            'phone' => $driver->user->phone,

            'kyc' => [
                'status' => $driver->kyc_status->value,
                'permits_work' => $driver->kyc_status->permitsWork(),
                // The driver-facing sentence, never the internal reason an
                // administrator recorded.
                'message' => $driver->kyc_status->driverFacingMessage(),
            ],

            'availability' => $driver->availability,
            'is_online' => $driver->isOnline(),

            'vehicle' => $driver->activeVehicle === null ? null : [
                'type' => $driver->activeVehicle->type->value,
                'label' => $driver->activeVehicle->type->label(),
                'plate' => $driver->activeVehicle->plate,
            ],

            'location' => $location === null ? null : [
                'recorded_at' => $location->recorded_at->toIso8601String(),
                'is_fresh' => $location->isFresh(),
                'h3_cell' => $location->h3_cell,
            ],

            'has_active_delivery' => $driver->hasActiveDelivery(),

            // The driver's score from customers' ratings after delivery
            // (package "After ordering"): the average of published driver
            // stars, and how many. Null average until someone has rated.
            'rating' => self::rating($driver),

            // The approved "photo of you" from the driver's documents, as a
            // signed link that works for an hour (enterprise gaps B2). Null
            // until one is approved: the app shows initials.
            'photo_url' => app(DriverPhoto::class)->url($driver),

            // Expiry dates of the documents in force, and any that have run
            // out and keep the driver offline (audit G-121).
            'document_expiry' => app(DocumentExpiry::class)->summary($driver),

            // Terms to accept before going online, and where pay goes, masked
            // (tracker G-121). The app opens the terms screen when
            // must_accept is true.
            'agreement' => [
                'version_in_force' => $agreements->inForce()?->version,
                'must_accept' => $agreements->mustAccept($driver),
            ],
            'payout_account' => app(PayoutAccounts::class)->inUse($driver)?->label,

            // The delivery company the driver works for, or null for a
            // TastyLife driver (logistics portal redesign): its name and
            // number, and whether it paused the driver and why.
            'company' => self::company($driver),
        ];
    }

    /** @return array<string, mixed>|null */
    private static function company(Driver $driver): ?array
    {
        $fleet = $driver->company();
        if ($fleet === null) {
            return null;
        }

        // A TastyLife driver's app shows TastyLife Logistics only when it
        // matters to them: they are paused, or shifts are required.
        if ($fleet->isTastyLife() && $driver->getAttribute('fleet_paused_at') === null && ! $fleet->require_shift) {
            return null;
        }

        return [
            'name' => (string) $fleet->getAttribute('name'),
            'phone' => $fleet->getAttribute('contact_phone'),
            'contact_name' => $fleet->getAttribute('contact_name'),
            'paused' => $driver->getAttribute('fleet_paused_at') !== null,
            'paused_reason' => $driver->getAttribute('fleet_paused_reason'),
            'shifts_required' => (bool) $fleet->getAttribute('require_shift'),
        ];
    }

    /** @return array{average: ?float, count: int} */
    private static function rating(Driver $driver): array
    {
        $count = (int) ($driver->getAttribute('rating_count') ?? 0);
        $total = (int) ($driver->getAttribute('rating_total') ?? 0);

        return ['average' => $count > 0 ? round($total / $count, 1) : null, 'count' => $count];
    }
}
