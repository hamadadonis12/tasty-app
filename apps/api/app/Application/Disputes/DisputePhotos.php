<?php

declare(strict_types=1);

namespace App\Application\Disputes;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Dispute;
use App\Models\DisputePhoto;
use App\Support\Images\PhotoCleaner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Photos a customer sends with a problem on an order (package "After
 * ordering", item 2), kept like proof-of-delivery photos:
 *
 * - decoded and re-encoded as a JPEG, which drops the EXIF position and
 *   anything that only pretends to be an image (PhotoCleaner);
 * - encrypted and kept on the private documents disk, never at a public URL;
 * - shown to the customer through links that work for a few minutes, and to
 *   support through the console's own route, which audits each view;
 * - removed after the retention period, counted from when the case closed,
 *   and never while it is still open (disputes:prune-photos).
 */
final class DisputePhotos
{
    public function store(Dispute $dispute, UploadedFile $photo, string $field = 'photos'): DisputePhoto
    {
        $clean = PhotoCleaner::clean($photo, $field);
        $path = "disputes/{$dispute->getAttribute('public_id')}/photo-".Str::uuid().'.jpg.enc';
        Storage::disk('documents')->put($path, Crypt::encryptString($clean['bytes']));

        try {
            return DisputePhoto::create([
                'dispute_id' => $dispute->getKey(),
                'path' => $path,
                'width' => $clean['width'],
                'height' => $clean['height'],
                'size_bytes' => strlen($clean['bytes']),
            ]);
        } catch (\Throwable $e) {
            Storage::disk('documents')->delete($path);

            throw $e;
        }
    }

    /** The photo itself, decrypted. */
    public function bytes(DisputePhoto $photo): string
    {
        $stored = $photo->path === null ? null : Storage::disk('documents')->get($photo->path);

        if ($stored === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return Crypt::decryptString($stored);
    }

    /**
     * A photo as the customer's app shows it: a link signed on the path and
     * put on the API's public address, working for a few minutes. No link
     * once the photo was removed.
     *
     * @return array{id: string, url: ?string, expires_at: ?string, removed: bool}
     */
    public static function present(DisputePhoto $photo, bool $signedLink = true): array
    {
        $kept = $photo->path !== null;
        $expires = now()->addMinutes(max(1, (int) config('support.photos.link_minutes', 5)));
        $link = $kept && $signedLink;

        return [
            'id' => $photo->public_id,
            'url' => $link
                ? rtrim((string) config('app.url'), '/').URL::temporarySignedRoute('files.dispute-photo', $expires, ['photo' => $photo->public_id], absolute: false)
                : null,
            'expires_at' => $link ? $expires->toIso8601String() : null,
            'removed' => ! $kept,
        ];
    }

    /**
     * Remove photos of cases closed more than the retention period ago.
     * Returns how many were removed. The row stays, marked removed.
     */
    public function prune(): int
    {
        $days = max(1, (int) config('retention.dispute_photos_days', 90));
        $removed = 0;

        DisputePhoto::query()
            ->whereNotNull('path')
            ->whereHas('dispute', fn ($q) => $q->whereIn('status', ['resolved', 'rejected'])
                ->where('resolved_at', '<', now()->subDays($days)))
            ->lazyById(500)
            ->each(function (DisputePhoto $photo) use (&$removed): void {
                Storage::disk('documents')->delete((string) $photo->path);
                $photo->forceFill(['path' => null, 'removed_at' => now()])->save();
                $removed++;
            });

        return $removed;
    }
}
