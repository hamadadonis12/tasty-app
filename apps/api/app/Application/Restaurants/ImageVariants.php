<?php

declare(strict_types=1);

namespace App\Application\Restaurants;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Wide pictures (restaurant covers, logos, promoted banners), checked and
 * stored in the sizes the app shows.
 *
 * Like menu photos (MenuImages), an upload is decoded and re-encoded rather
 * than stored as sent: that drops the camera's metadata (often the GPS
 * position it was taken at) and a file that only claims to be a picture does
 * not survive it.
 *
 * Each picture is cut to the shape it is shown in (a cover is 16:9, a banner
 * 2:1, a logo square), taking the middle, and saved at each width in the
 * shape's list, as WebP (small, for the apps) and JPEG (for anything that
 * cannot read WebP). A picture smaller than the shape's minimum is refused
 * rather than blown up into a blur, and so is one far too long or too tall
 * to cut sensibly.
 *
 * Files go on the same disk as menu photos, under a fresh name each time, so
 * a cache can keep a URL forever.
 */
final class ImageVariants
{
    /** About 40 megapixels: any phone photo, and well inside the memory limit. */
    private const MAX_PIXELS = 40_000_000;

    /** How far from the target shape an upload may be and still be cut. */
    private const MAX_STRETCH = 2.0;

    /**
     * The shapes: width over height, the smallest upload accepted, and the
     * widths stored.
     *
     * @var array<string, array{ratio: float, min_width: int, min_height: int, widths: list<int>}>
     */
    public const SHAPES = [
        'cover' => ['ratio' => 16 / 9, 'min_width' => 800, 'min_height' => 450, 'widths' => [1200, 600]],
        'banner' => ['ratio' => 2.0, 'min_width' => 800, 'min_height' => 400, 'widths' => [1200, 600]],
        'logo' => ['ratio' => 1.0, 'min_width' => 160, 'min_height' => 160, 'widths' => [512, 128]],
    ];

    /** The validation rule every upload endpoint uses: type and file size. */
    public const UPLOAD_RULES = ['required', 'file', 'image', 'mimes:jpg,jpeg,png,webp', 'max:5120'];

    /**
     * Check, cut, resize and store an upload.
     *
     * @return list<array{width: int, height: int, format: string, path: string}>
     */
    public function store(UploadedFile $upload, string $shape, string $folder): array
    {
        $spec = self::SHAPES[$shape];
        $image = $this->decode($upload, $spec);
        $image = $this->cropTo($image, $spec['ratio']);

        $stem = trim($folder, '/').'/'.Str::random(20);
        $disk = Storage::disk('menu_images');
        $variants = [];
        $done = [];

        foreach ($spec['widths'] as $width) {
            // Never wider than what was uploaded: no blown-up copies.
            $width = min($width, imagesx($image));
            if (isset($done[$width])) {
                continue;
            }
            $done[$width] = true;
            $height = (int) round($width / $spec['ratio']);
            // Bicubic where the GD build has it; some (system libgd 2.3)
            // return false for it, which stored a cover with no sizes.
            $sized = imagescale($image, $width, $height, IMG_BICUBIC) ?: imagescale($image, $width, $height);
            if ($sized === false) {
                continue;
            }

            foreach ($this->encode($sized) as $format => $bytes) {
                $path = "{$stem}-{$width}.{$format}";
                $disk->put($path, $bytes, [
                    'visibility' => 'public',
                    'ContentType' => $format === 'webp' ? 'image/webp' : 'image/jpeg',
                ]);
                $variants[] = ['width' => $width, 'height' => $height, 'format' => $format, 'path' => $path];
            }
            imagedestroy($sized);
        }
        imagedestroy($image);

        return $variants;
    }

    /**
     * Remove stored files.
     *
     * @param  array<mixed>|null  $variants  as read back from the database
     */
    public function delete(?array $variants): void
    {
        $paths = array_values(array_filter(array_map(fn ($v): ?string => is_array($v) ? ($v['path'] ?? null) : null, $variants ?? [])));
        if ($paths !== []) {
            Storage::disk('menu_images')->delete($paths);
        }
    }

    /**
     * What the apps get: the main picture (the widest JPEG) and every size.
     *
     * @param  array<mixed>|null  $variants  as read back from the database
     * @return array{url: ?string, sizes: list<array{width: int, height: int, jpeg: ?string, webp: ?string}>}
     */
    public static function present(?array $variants): array
    {
        $bySize = [];
        foreach ($variants ?? [] as $v) {
            if (! is_array($v) || ! isset($v['width'], $v['height'], $v['format'], $v['path'])) {
                continue;
            }
            $key = (int) $v['width'];
            $bySize[$key] ??= ['width' => $key, 'height' => (int) $v['height'], 'jpeg' => null, 'webp' => null];
            $bySize[$key][$v['format'] === 'webp' ? 'webp' : 'jpeg'] = Storage::disk('menu_images')->url((string) $v['path']);
        }
        krsort($bySize);
        $sizes = array_values($bySize);

        return ['url' => $sizes[0]['jpeg'] ?? $sizes[0]['webp'] ?? null, 'sizes' => $sizes];
    }

    /**
     * @param  array{ratio: float, min_width: int, min_height: int, widths: list<int>}  $spec
     */
    private function decode(UploadedFile $upload, array $spec): GdImage
    {
        // Size read from the header before decoding (audit NF-010): a small
        // file can claim enormous dimensions.
        $size = @getimagesize($upload->getRealPath());
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'image' => [__('That file could not be read as a photograph.')],
            ]);
        }

        [$width, $height] = [$size[0], $size[1]];

        if ($width * $height > self::MAX_PIXELS) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'image' => [__('That photograph is too large. Use one under 40 megapixels.')],
            ]);
        }

        if ($width < $spec['min_width'] || $height < $spec['min_height']) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'image' => [__('This picture is too small. Use one at least :width × :height pixels.', [
                    'width' => $spec['min_width'], 'height' => $spec['min_height'],
                ])],
            ]);
        }

        $stretch = ($width / $height) / $spec['ratio'];
        if ($stretch > self::MAX_STRETCH || $stretch < 1 / self::MAX_STRETCH) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'image' => [__('This picture is too long or too tall to be cut to shape. Use one closer to :shape.', [
                    'shape' => $this->shapeName($spec['ratio']),
                ])],
            ]);
        }

        $image = @imagecreatefromstring((string) file_get_contents($upload->getRealPath()));
        if ($image === false) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'image' => [__('That file could not be read as a photograph.')],
            ]);
        }

        // Transparency is flattened onto white, not the black JPEG gives it.
        $flat = imagecreatetruecolor(imagesx($image), imagesy($image));
        imagefill($flat, 0, 0, (int) imagecolorallocate($flat, 255, 255, 255));
        imagecopy($flat, $image, 0, 0, 0, 0, imagesx($image), imagesy($image));
        imagedestroy($image);

        return $flat;
    }

    /** The middle of the picture, in the target shape. */
    private function cropTo(GdImage $image, float $ratio): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);

        if (abs($width / $height - $ratio) < 0.01) {
            return $image;
        }

        if ($width / $height > $ratio) {
            $newWidth = (int) round($height * $ratio);
            $rect = ['x' => intdiv($width - $newWidth, 2), 'y' => 0, 'width' => $newWidth, 'height' => $height];
        } else {
            $newHeight = (int) round($width / $ratio);
            $rect = ['x' => 0, 'y' => intdiv($height - $newHeight, 2), 'width' => $width, 'height' => $newHeight];
        }

        $cropped = imagecrop($image, $rect);
        if ($cropped === false) {
            return $image;
        }
        imagedestroy($image);

        return $cropped;
    }

    /** @return array<string, string> format => bytes */
    private function encode(GdImage $image): array
    {
        $out = [];

        if (function_exists('imagewebp')) {
            ob_start();
            imagewebp($image, null, 80);
            $out['webp'] = (string) ob_get_clean();
        }

        ob_start();
        imagejpeg($image, null, 85);
        $out['jpg'] = (string) ob_get_clean();

        return $out;
    }

    private function shapeName(float $ratio): string
    {
        return match (true) {
            abs($ratio - 1.0) < 0.01 => __('a square'),
            abs($ratio - 2.0) < 0.01 => '2:1',
            default => '16:9',
        };
    }
}
