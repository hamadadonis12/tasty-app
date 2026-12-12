<?php

declare(strict_types=1);

namespace App\Support\Files;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use GdImage;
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
 * calls another for the file handling.
 */
final class PrivatePhotos
{
    public const DISK = 'documents';

    private const MAX_EDGE = 1600;

    /*
     * About 16 megapixels (review of PR #52): any phone camera's own photo,
     * and one decoded buffer of at most ~64 MB, inside the workers' 256 MB.
     * Checked from the file header before anything is decoded.
     */
    private const MAX_PIXELS = 16_000_000;

    /**
     * Clean $photo and keep it, encrypted, at $path. Errors name $field.
     *
     * @return int the size of the cleaned JPEG, in bytes
     */
    public function store(UploadedFile $photo, string $path, string $field = 'photo'): int
    {
        $bytes = $this->clean($photo, $field);
        Storage::disk(self::DISK)->put($path, Crypt::encryptString($bytes));

        return strlen($bytes);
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
     * Decode, check, scale and re-encode an upload as a JPEG.
     *
     * Re-encoding keeps the pixels and nothing else: EXIF (GPS position,
     * camera, time), XMP and any embedded payload are gone.
     */
    public function clean(UploadedFile $photo, string $field = 'photo'): string
    {
        $size = @getimagesize((string) $photo->getRealPath());

        if ($size === false || ! in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $size[0] < 1 || $size[1] < 1) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                $field => [__('Upload a photo (JPEG, PNG or WebP).')],
            ]);
        }

        if ($size[0] * $size[1] > self::MAX_PIXELS) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                $field => [__('That photograph is too large. Use one under 16 megapixels.')],
            ]);
        }

        $image = @imagecreatefromstring((string) file_get_contents((string) $photo->getRealPath()));

        if (! $image instanceof GdImage) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                $field => [__('That file could not be read as a photograph.')],
            ]);
        }

        /*
         * Decoded once, then copied straight into a canvas of at most
         * MAX_EDGE, white behind any transparency: one full-size buffer,
         * never two.
         */
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1.0, self::MAX_EDGE / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        $flat = imagecreatetruecolor($targetWidth, $targetHeight);
        imagefill($flat, 0, 0, (int) imagecolorallocate($flat, 255, 255, 255));
        imagecopyresampled($flat, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
        imagedestroy($image);

        ob_start();
        imagejpeg($flat, null, 82);
        $bytes = (string) ob_get_clean();
        imagedestroy($flat);

        return $bytes;
    }
}
