<?php

declare(strict_types=1);

namespace App\Support\Images;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use GdImage;
use Illuminate\Http\UploadedFile;

/**
 * Decode, check, scale and re-encode an uploaded photo as a JPEG.
 *
 * Used for every photo people send us: proof-of-delivery photos (feature
 * #41) and photos sent with a problem on an order (package "After
 * ordering"). Re-encoding keeps the pixels and nothing else: EXIF (the GPS
 * position of a front door, the camera, the time), XMP and anything that
 * only pretends to be an image are gone.
 */
final class PhotoCleaner
{
    private const MAX_EDGE = 1600;

    /*
     * About 16 megapixels (review of PR #52): any phone camera's own photo,
     * and one decoded buffer of at most ~64 MB, inside the workers' 256 MB.
     * Checked from the file header before anything is decoded.
     */
    private const MAX_PIXELS = 16_000_000;

    /**
     * @param  string  $field  the form field named in a validation error
     * @return array{bytes: string, width: int, height: int}
     */
    public static function clean(UploadedFile $photo, string $field = 'photo'): array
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

        return ['bytes' => $bytes, 'width' => $targetWidth, 'height' => $targetHeight];
    }

    /**
     * A small square-ish copy of a stored photo, re-encoded as a JPEG (no
     * metadata), at most $edge pixels on its longer side. Null when the bytes
     * are not a photo GD can read, or one too large to decode safely. Used
     * for the driver's own profile photo (enterprise gaps B2).
     */
    public static function thumbnail(string $bytes, int $edge = 400): ?string
    {
        $size = @getimagesizefromstring($bytes);

        if ($size === false || ! in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)
            || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::MAX_PIXELS) {
            return null;
        }

        $image = @imagecreatefromstring($bytes);

        if (! $image instanceof GdImage) {
            return null;
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1.0, max(16, $edge) / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        $flat = imagecreatetruecolor($targetWidth, $targetHeight);
        imagefill($flat, 0, 0, (int) imagecolorallocate($flat, 255, 255, 255));
        imagecopyresampled($flat, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
        imagedestroy($image);

        ob_start();
        imagejpeg($flat, null, 82);
        $out = (string) ob_get_clean();
        imagedestroy($flat);

        return $out;
    }
}
