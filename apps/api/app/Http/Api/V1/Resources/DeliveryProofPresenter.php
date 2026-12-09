<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Resources;

use App\Models\Delivery;
use Illuminate\Support\Facades\URL;

/**
 * A proof-of-delivery photo as a screen shows it (feature #41): when it was
 * taken, whether the order was left at the door, whether the photo is still
 * kept, and - for the customer app only - a link that works for a few
 * minutes. Never the storage path.
 *
 * The admin console gets no link: its server calls the API on an internal
 * host, so a link signed for that host would not open in an operator's
 * browser. It fetches the photo through its own authenticated route instead
 * (GET /admin/deliveries/{delivery}/proof-photo), which checks the
 * permission and audits each view.
 */
final class DeliveryProofPresenter
{
    /** @return array{taken_at: ?string, left_at_door: bool, has_photo: bool, photo_url: ?string, photo_expires_at: ?string, removed_at: ?string}|null */
    public static function make(?Delivery $delivery, bool $signedLink = true): ?array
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
        $link = $kept && $signedLink;
        $expires = now()->addMinutes(max(1, (int) config('handover.proof_photo.link_minutes', 5)));

        return [
            'taken_at' => $taken?->toIso8601String(),
            'left_at_door' => (bool) $delivery->getAttribute('left_at_door'),
            'has_photo' => $kept,
            // Signed on the path and put on the public address (APP_URL),
            // for the customer app; none for the console (see above).
            'photo_url' => $link ? self::link((string) $delivery->getAttribute('public_id'), $expires) : null,
            'photo_expires_at' => $link ? $expires->toIso8601String() : null,
            // Deleted after the retention period (docs/ops/data-retention.md).
            'removed_at' => $removed?->toIso8601String(),
        ];
    }

    /**
     * Signed on the path only and put on the API's public address
     * (APP_URL): a link built from the address the request came in on would
     * point at whatever host asked, which for a server-side caller is one no
     * browser can reach (review of PR #52).
     */
    private static function link(string $delivery, \DateTimeInterface $expires): string
    {
        $path = URL::temporarySignedRoute('files.delivery-proof', $expires, ['delivery' => $delivery], absolute: false);

        return rtrim((string) config('app.url'), '/').$path;
    }
}
