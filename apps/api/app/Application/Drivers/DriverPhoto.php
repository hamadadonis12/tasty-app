<?php

declare(strict_types=1);

namespace App\Application\Drivers;

use App\Models\Driver;
use App\Models\DriverDocument;
use App\Support\Images\PhotoCleaner;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * The driver's profile photo in the driver app (enterprise gaps B2).
 *
 * It is the "photo of you" the driver sent with their documents, once an
 * administrator approved it - never one still waiting for review, and never
 * the identity card. The stored file stays encrypted on the private disk; the
 * app gets a signed link that works for `link_minutes`, and what that link
 * returns is a small re-encoded copy, with no camera or GPS details.
 */
final class DriverPhoto
{
    public const LINK_MINUTES = 60;

    public function approvedFor(Driver $driver): ?DriverDocument
    {
        return DriverDocument::query()
            ->where('driver_id', $driver->getKey())
            ->where('type', 'photo')
            ->where('status', 'approved')
            ->whereNotNull('file_path')
            ->orderByDesc('reviewed_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * A signed link to the photo, on the API's public address, or null when
     * there is no approved photo (the app shows initials) or it is a PDF.
     */
    public function url(Driver $driver): ?string
    {
        $document = $this->approvedFor($driver);

        if ($document === null || str_contains((string) $document->file_path, '.pdf')) {
            return null;
        }

        // Signed on the path only, put on APP_URL (as delivery proofs).
        $path = URL::temporarySignedRoute('files.driver-photo', now()->addMinutes(self::LINK_MINUTES), ['document' => $document->public_id], absolute: false);

        return rtrim((string) config('app.url'), '/').$path;
    }

    /**
     * The small JPEG for a signed link's document, or null when it is not an
     * approved photo any more (replaced, removed by retention, unreadable).
     */
    public function thumbnail(string $documentPublicId): ?string
    {
        $document = DriverDocument::query()
            ->where('public_id', $documentPublicId)
            ->where('type', 'photo')
            ->where('status', 'approved')
            ->first();
        $path = $document?->file_path;

        if ($path === null || $path === '') {
            return null;
        }

        $stored = Storage::disk('documents')->get($path);

        if ($stored === null) {
            return null;
        }

        $bytes = str_ends_with($path, '.enc') ? Crypt::decryptString($stored) : $stored;

        return PhotoCleaner::thumbnail($bytes);
    }
}
