<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Resources;

use App\Models\Delivery;
use Illuminate\Support\Facades\URL;

/**
 * A proof-of-delivery photo as a screen shows it (feature #41): when it was
 * taken, whether the order was left at the door, and a link that works for a
 * few minutes only. Never the storage path.
 */
final class DeliveryProofPresenter
{
    /** @return array{taken_at: ?string, left_at_door: bool, photo_url: ?string, photo_expires_at: ?string, removed_at: ?string}|null */
    public static function make(?Delivery $delivery): ?array
    {
        if ($delivery === null) {
            return null;
        }

        $taken = $delivery->getAttribute('proof_photo_taken_at');
        $removed = $delivery->getAttribute('proof_photo_removed_at');

        if ($taken === null && ! (bool) $delivery->getAttribute('left_at_door')) {
            return null;
        }

        $kept = $delivery->getAttribute('proof_photo_path') !== null;
        $expires = now()->addMinutes(max(1, (int) config('handover.proof_photo.link_minutes', 5)));

        return [
            'taken_at' => $taken?->toIso8601String(),
            'left_at_door' => (bool) $delivery->getAttribute('left_at_door'),
            'photo_url' => $kept ? self::link((string) $delivery->getAttribute('public_id'), $expires) : null,
            'photo_expires_at' => $kept ? $expires->toIso8601String() : null,
            // Deleted after the retention period (docs/ops/data-retention.md).
            'removed_at' => $removed?->toIso8601String(),
        ];
    }

    /**
     * Signed on the path only and put on the API's public address
     * (APP_URL). The admin console asks the API over the internal network,
     * so a link built from the address the request came in on pointed at a
     * host no browser can reach (review of PR #52).
     */
    private static function link(string $delivery, \DateTimeInterface $expires): string
    {
        $path = URL::temporarySignedRoute('files.delivery-proof', $expires, ['delivery' => $delivery], absolute: false);

        return rtrim((string) config('app.url'), '/').$path;
    }
}
