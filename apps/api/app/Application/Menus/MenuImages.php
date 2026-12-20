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

    /** The cover photo's smallest size: below it, a dish looks blurred on a phone. */
    public const MIN_WIDTH = 400;

    public const MIN_HEIGHT = 300;

    /** Square, for menu lists: cut from the centre, so the dish belongs in the middle. */
    public const THUMB_EDGE = 400;

    /** For the dish page, longest edge. */
    public const MEDIUM_EDGE = 800;

    public function replace(MenuItem $item, UploadedFile $upload): string
    {
        // The cover is shown everywhere, so it has a minimum size and comes
        // in smaller copies (restaurant portal, "Menu table").
        $size = @getimagesize($upload->getRealPath());
        if ($size !== false && ($size[0] < self::MIN_WIDTH || $size[1] < self::MIN_HEIGHT)) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'image' => [__('Use a photo of at least :width × :height pixels.', ['width' => self::MIN_WIDTH, 'height' => self::MIN_HEIGHT])],
            ]);
        }

        $path = $this->store($item, $upload);
        $variants = $this->variants($item, Storage::disk('menu_images')->get($path) ?? '');
        $disk = Storage::disk('menu_images');

        // The old files are removed once the new ones are safely written. They
        // used to stay forever, so every replaced photo was storage nobody
        // could reach and nobody would ever clean up.
        $previous = $item->image_path;
        $previousVariants = (array) ($item->getAttribute('image_variants') ?? []);
        $item->forceFill(['image_path' => $path, 'image_variants' => $variants])->save();

        if ($previous !== null && $previous !== $path) {
            $disk->delete($previous);
        }
        foreach ($previousVariants as $old) {
            if (is_string($old) && ! in_array($old, $variants, true)) {
                $disk->delete($old);
            }
        }

        return $path;
    }

    /**
     * The cover's smaller copies, by size name, as URLs (null for a photo
     * uploaded before they existed).
     *
     * @return array{thumb: ?string, medium: ?string}
     */
    public static function variantUrls(MenuItem $item): array
    {
        $variants = (array) ($item->getAttribute('image_variants') ?? []);

        return [
            'thumb' => isset($variants['thumb']) ? self::url((string) $variants['thumb']) : null,
            'medium' => isset($variants['medium']) ? self::url((string) $variants['medium']) : null,
        ];
    }

    /**
     * Make the square thumbnail and the medium copy from the stored (already
     * cleaned) JPEG. A size the server could not make is left out; the
     * apps then use the full photo.
     *
     * @return array{thumb?: string, medium?: string}
     */
    private function variants(MenuItem $item, string $jpeg): array
    {
        $disk = Storage::disk('menu_images');
        $base = 'menu-items/'.$item->public_id.'/'.Str::random(16);
        $made = [];

        foreach (['thumb' => self::THUMB_EDGE, 'medium' => self::MEDIUM_EDGE] as $name => $edge) {
            $image = @imagecreatefromstring($jpeg);
            if ($image === false) {
                continue;
            }
            $image = $name === 'thumb' ? $this->squareCrop($image, $edge) : $this->fitWithin($image, $edge);

            ob_start();
            imagejpeg($image, null, 82);
            $bytes = (string) ob_get_clean();
            imagedestroy($image);

            $path = "{$base}-{$name}.jpg";
            $disk->put($path, $bytes, ['visibility' => 'public', 'ContentType' => 'image/jpeg']);
            $made[$name] = $path;
        }

        return $made;
    }

    private function squareCrop(GdImage $image, int $edge): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $side = min($width, $height);
        $square = imagecreatetruecolor($edge, $edge);
        imagecopyresampled($square, $image, 0, 0, intdiv($width - $side, 2), intdiv($height - $side, 2), $edge, $edge, $side, $side);
        imagedestroy($image);

        return $square;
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

    /**
     * Take the cover photo off a dish (staging report, S15): the dish shows
     * no photo again, and the files go. Returns the path that was removed.
     */
    public function removeCover(MenuItem $item): ?string
    {
        $previous = $item->image_path;
        $variants = (array) ($item->getAttribute('image_variants') ?? []);
        $item->forceFill(['image_path' => null, 'image_variants' => null])->save();

        $disk = Storage::disk('menu_images');
        if ($previous !== null) {
            $disk->delete($previous);
        }
        foreach ($variants as $old) {
            if (is_string($old)) {
                $disk->delete($old);
            }
        }

        return $previous;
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

    /**
     * The photo's link: a path on the picture disk, or a full https link
     * kept as it is (demo pictures, `demo:pictures`). A plain-http link is
     * never sent.
     */
    public static function url(?string $path): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $path) === 1) {
            return str_starts_with(strtolower($path), 'https://') ? $path : null;
        }

        return Storage::disk('menu_images')->url($path);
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
