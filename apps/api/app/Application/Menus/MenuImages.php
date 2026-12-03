<?php

declare(strict_types=1);

namespace App\Application\Menus;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\MenuItem;
use App\Models\MenuItemPhoto;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Menu photographs, cleaned before anybody sees them.
 *
 * A phone photograph carries EXIF metadata - the camera, the time, and very
 * often the GPS position it was taken at, which for a kitchen photographed by
 * its owner can be their home. Uploads were stored byte for byte and served to
 * every customer. They are now decoded and re-encoded: that keeps the pixels
 * and drops every block of metadata, and it also neutralises a file that only
 * claims to be an image, because whatever it really is will not survive
 * becoming a JPEG.
 *
 * Done inline rather than in a queued job, so the URL the owner gets back is
 * the final image rather than a placeholder that changes later. A 5 MB photo
 * takes a fraction of a second.
 */
final class MenuImages
{
    /** Longest edge. A phone screen never shows more, and it bounds storage. */
    private const MAX_EDGE = 1600;

    /** About 40 megapixels: any phone photo, and well inside the memory limit. */
    private const MAX_PIXELS = 40_000_000;

    /** Photos a dish may carry besides its cover (audit G-125). */
    public const MAX_EXTRA_PHOTOS = 6;

    public function replace(MenuItem $item, UploadedFile $upload): string
    {
        $path = $this->store($item, $upload);
        $disk = Storage::disk('menu_images');

        // The old file is removed once the new one is safely written. It used
        // to stay forever, so every replaced photo was storage nobody could
        // reach and nobody would ever clean up.
        $previous = $item->image_path;
        $item->forceFill(['image_path' => $path])->save();

        if ($previous !== null && $previous !== $path) {
            $disk->delete($previous);
        }

        return $path;
    }

    /**
     * Add a photo to a dish's gallery, cleaned the same way as the cover.
     */
    public function addPhoto(MenuItem $item, UploadedFile $upload): MenuItemPhoto
    {
        if ($item->photos()->count() >= self::MAX_EXTRA_PHOTOS) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'image' => [__('A dish can have at most :count extra photos.', ['count' => self::MAX_EXTRA_PHOTOS])],
            ]);
        }

        $path = $this->store($item, $upload);

        return $item->photos()->create([
            'path' => $path,
            'position' => (int) $item->photos()->max('position') + 1,
        ]);
    }

    /** Remove a gallery photo and its file. */
    public function deletePhoto(MenuItemPhoto $photo): void
    {
        $path = (string) $photo->getAttribute('path');
        $photo->delete();
        Storage::disk('menu_images')->delete($path);
    }

    /**
     * Decode, strip, scale and store an upload; returns the stored path.
     */
    private function store(MenuItem $item, UploadedFile $upload): string
    {
        $image = $this->decode($upload);
        $image = $this->fitWithin($image, self::MAX_EDGE);

        ob_start();
        imagejpeg($image, null, 85);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        // A fresh name every time, so a CDN can cache an image forever: a new
        // photo is a new URL, never the same URL with different content.
        $path = 'menu-items/'.$item->public_id.'/'.Str::random(16).'.jpg';

        Storage::disk('menu_images')->put($path, $bytes, ['visibility' => 'public', 'ContentType' => 'image/jpeg']);

        return $path;
    }

    public static function url(?string $path): ?string
    {
        return $path === null ? null : Storage::disk('menu_images')->url($path);
    }

    private function decode(UploadedFile $upload): GdImage
    {
        /*
         * Size checked from the file header before decoding (audit NF-010).
         * A small file can claim enormous dimensions; decoding it whole blew
         * the memory limit and crashed the request.
         */
        $size = @getimagesize($upload->getRealPath());
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'image' => [__('That file could not be read as a photograph.')],
            ]);
        }

        if ($size[0] * $size[1] > self::MAX_PIXELS) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'image' => [__('That photograph is too large. Use one under 40 megapixels.')],
            ]);
        }

        $image = @imagecreatefromstring((string) file_get_contents($upload->getRealPath()));

        if ($image === false) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'image' => [__('That file could not be read as a photograph.')],
            ]);
        }

        // PNG and WebP may carry transparency. Flatten onto white rather than
        // the black a JPEG would otherwise give it.
        $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
        imagedestroy($image);

        return $flat;
    }

    private function fitWithin(GdImage $image, int $max): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);

        if ($width <= $max && $height <= $max) {
            return $image;
        }

        $scale = $max / max($width, $height);
        $resized = imagescale($image, (int) round($width * $scale), (int) round($height * $scale));
        imagedestroy($image);

        return $resized;
    }
}
