<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Resources;

use App\Application\Drivers\DriverAgreements;
use App\Application\Drivers\PayoutAccounts;
use App\Domain\Accounts\Permission;
use App\Models\DeviceToken;
use App\Models\Driver;
use App\Models\User;
use App\Support\Security\ContactMask;

/**
 * A driver as an administrator sees them.
 *
 * Considerably more than a restaurant sees, and still not everything: identity
 * documents are behind a separate permission from the roster, because needing
 * to see who is on shift is not a reason to open someone's papers.
 */
final class AdminDriverResource
{
    public static function make(Driver $driver, User $viewer, bool $detailed = false): array
    {
        $location = $driver->currentLocation;
        $delivery = $driver->activeDelivery();

        $payload = [
            'id' => $driver->public_id,
            'name' => $driver->user->name,
            // Masked ("••••••••4567"); in full only through "Show number"
            // (ContactRevealController), which is audited.
            'phone' => ContactMask::phone($driver->user->phone),
            /**
             * The email given when applying. Never verified: contact details,
             * not a sign-in (review L6).
             *
             * @var string|null
             */
            'contact_email' => $driver->getAttribute('contact_email'),
            'managed_by' => $driver->managed_by,
            'kyc_status' => $driver->kyc_status->value,
            'kyc_reason' => $driver->kyc_reason,
            'kyc_decided_at' => $driver->kyc_decided_at?->toIso8601String(),

            'availability' => $driver->availability,
            'is_online' => $driver->isOnline(),
            'suspended' => $driver->user->isSuspended(),

            'vehicle' => $driver->activeVehicle === null ? null : [
                'type' => $driver->activeVehicle->type->value,
                'plate' => $driver->activeVehicle->plate,
            ],

            /*
             * Freshness rather than a live map pin.
             *
             * Operations needs to know whether a position can be trusted and
             * roughly where the driver is working; it does not need a
             * second-by-second trail of someone's movements. The H3 cell gives
             * the operational area, which is what dispatch decisions are
             * actually made on.
             */
            'location' => $location === null ? null : [
                'h3_cell' => $location->h3_cell,
                'recorded_at' => $location->recorded_at->toIso8601String(),
                'is_fresh' => $location->isFresh(),
                'seconds_since_fix' => (int) $location->recorded_at->diffInSeconds(now()),
            ],

            'active_delivery' => $delivery === null ? null : [
                'id' => $delivery->public_id,
                'stage' => $delivery->stage->value,
                'order_reference' => $delivery->order->reference,
            ],
        ];

        if (! $detailed) {
            return $payload;
        }

        $payload['vehicles'] = $driver->vehicles->map(fn ($v): array => [
            'id' => $v->public_id,
            'type' => $v->type->value,
            'plate' => $v->plate,
            'active' => $v->active,
        ])->values()->all();

        $payload['kyc_history'] = $driver->kycEvents->map(fn ($e): array => [
            'from' => $e->from_status,
            'to' => $e->to_status,
            'reason' => $e->reason,
            'occurred_at' => $e->occurred_at->toIso8601String(),
        ])->values()->all();

        /*
         * The phones the driver uses the app on, newest first: which system,
         * whether offers can be pushed to it, and whether it is the phone
         * they signed up on. Never the push token itself.
         */
        $payload['devices'] = DeviceToken::where('user_id', $driver->user_id)
            ->where('app', 'driver')
            ->orderByDesc('last_seen_at')
            ->get()
            ->map(fn (DeviceToken $d): array => [
                'platform' => $d->getAttribute('platform'),
                'model' => $d->getAttribute('model'),
                'os_version' => $d->getAttribute('os_version'),
                'app_version' => $d->getAttribute('app_version'),
                'push' => $d->getAttribute('token') !== null,
                'push_service' => $d->getAttribute('push_service'),
                'signed_up_on' => (bool) $d->getAttribute('registered_at_signup'),
                'last_seen_at' => $d->getAttribute('last_seen_at')?->toIso8601String(),
            ])->values()->all();

        // The terms they accepted, and where they are paid, masked (tracker
        // G-121). The full number is behind admin.driver.payout.verify.
        $agreements = app(DriverAgreements::class);
        $inForce = $agreements->inForce();
        $accepted = $agreements->lastAccepted($driver);
        $payload['agreement'] = [
            'version_in_force' => $inForce?->version,
            'accepted_version' => $accepted?->agreement?->version,
            'accepted_at' => $accepted?->accepted_at->toIso8601String(),
            'accepted_ip' => $accepted?->ip_address,
            'accepted_device' => $accepted->device_id ?? $accepted?->user_agent,
            'must_accept' => $inForce !== null && $agreements->acceptanceOf($driver, $inForce) === null,
        ];
        $payouts = app(PayoutAccounts::class);
        $payload['payout_account'] = [
            'in_use' => $payouts->inUse($driver)?->label,
            'waiting' => $payouts->waiting($driver)?->label,
        ];

        /*
         * Documents only for a holder of drivers.kyc.review.
         *
         * A dispatcher watching the live board holds admin.driver.view and
         * should never see identity papers; the two permissions exist
         * separately for exactly this line.
         */
        if ($viewer->hasPermissionTo(Permission::AdminDriverKycReview->value)) {
            $payload['documents'] = $driver->documents->map(fn ($d): array => [
                'id' => $d->public_id,
                'type' => $d->type,
                'status' => $d->status,
                'reviewed_at' => $d->reviewed_at?->toIso8601String(),
                // When a reviewer first opened it; null: nobody has, and it
                // cannot be accepted yet (staging report, S7).
                'opened_at' => $d->getAttribute('opened_at')?->toIso8601String(),
                // When it runs out (audit G-121).
                'expires_on' => $d->getAttribute('expires_on')?->format('Y-m-d'),
                // The file is deleted a set time after the decision (G-71);
                // the record of it stays.
                'file_removed_at' => $d->getAttribute('file_removed_at')?->toIso8601String(),
                // A reference for the reviewer to open, not the file itself.
                'reference' => $d->public_id,
            ])->values()->all();
        }

        return $payload;
    }
}
