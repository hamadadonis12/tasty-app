<?php

declare(strict_types=1);

namespace App\Support\Files;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Support\Images\PhotoCleaner;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;

/**
 * Photographs people send us, kept the way proof-of-delivery photos are
 * (feature #41; customer problem reports, plan S2).
 *
 * Every photo:
 *
 * - is decoded and re-encoded as a JPEG, which drops every metadata block -
 *   the EXIF GPS position of a customer's home included - and anything that
 *   only pretends to be an image;
 * - is encrypted and kept on the private documents disk, never at a public
 *   URL; the caller shows it through a short-lived signed link or an
 *   authenticated, audited route.
 *
 * Shared by the modules that keep photos (Fulfilment's delivery proofs,
 * Support's problem reports), so each keeps its own rows and rules and none
 * calls another for the file handling. The decoding and re-encoding itself
 * is PhotoCleaner's, which the public pictures (covers, banners) use too.
 */
final class PrivatePhotos
{
    public const DISK = 'documents';

    /**
     * Clean $photo and keep it, encrypted, at $path. Errors name $field.
     *
     * @return int the size of the cleaned JPEG, in bytes
     */
    public function store(UploadedFile $photo, string $path, string $field = 'photo'): int
    {
        return $this->keep($photo, $path, $field)['size_bytes'];
    }

    /**
     * As store(), with the cleaned picture's size in pixels.
     *
     * @return array{size_bytes: int, width: int, height: int}
     */
    public function keep(UploadedFile $photo, string $path, string $field = 'photo'): array
    {
        $clean = PhotoCleaner::clean($photo, $field);
        Storage::disk(self::DISK)->put($path, Crypt::encryptString($clean['bytes']));

        return ['size_bytes' => strlen($clean['bytes']), 'width' => $clean['width'], 'height' => $clean['height']];
    }

    /** The photo itself, decrypted; not found when the file has gone. */
    public function read(?string $path): string
    {
        $stored = is_string($path) && $path !== '' ? Storage::disk(self::DISK)->get($path) : null;

        if ($stored === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return Crypt::decryptString($stored);
    }

    public function delete(?string $path): void
    {
        if (is_string($path) && $path !== '') {
            Storage::disk(self::DISK)->delete($path);
        }
    }

    /**
     * Decode, check, scale and re-encode an upload as a JPEG: the pixels and
     * nothing else (EXIF, XMP and any embedded payload are gone).
     */
    public function clean(UploadedFile $photo, string $field = 'photo'): string
    {
        return PhotoCleaner::clean($photo, $field)['bytes'];
    }
}
