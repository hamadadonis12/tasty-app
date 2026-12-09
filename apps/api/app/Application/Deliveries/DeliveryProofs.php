<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\City;
use App\Models\Delivery;
use App\Models\Driver;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Proof-of-delivery photos (missing feature #41).
 *
 * The driver photographs the hand-over: the bag in the customer's hand, or
 * at the door when the customer asked for it to be left there. The photo:
 *
 * - is decoded and re-encoded as a JPEG, which drops every metadata block -
 *   the EXIF GPS position of a customer's front door included - and anything
 *   that only pretends to be an image;
 * - is encrypted and kept on the private documents disk, next to driver
 *   documents and failed-delivery evidence, never at a public URL;
 * - is shown only through short-lived signed links (DeliveryProofPresenter),
 *   to operations, and to the customer when the order was left at the door;
 * - is deleted after the retention period (config/retention.php), unless a
 *   dispute about the order is still open (docs/ops/data-retention.md).
 *
 * Optional by default. Required everywhere by setting, or for one city in
 * the admin console, and always for an order left at the door.
 */
final class DeliveryProofs
{
    /** Stages at which the driver is at, or nearly at, the door. */
    private const STAGES = [DeliveryStage::ToCustomer, DeliveryStage::Arrived, DeliveryStage::Handover];

    private const MAX_EDGE = 1600;

    /*
     * About 16 megapixels (review of PR #52): any phone camera's own photo,
     * and one decoded buffer of at most ~64 MB, inside the workers' 256 MB.
     * Checked from the file header before anything is decoded; the driver
     * app sends 1600 px already.
     */
    private const MAX_PIXELS = 16_000_000;

    /**
     * Whether a hand-over with the customer's code needs a photo first: by
     * the city's setting, or the platform's. (Leaving an order at the door
     * always needs one; HandoverService::leaveAtDoor checks that itself.)
     */
    public function isRequired(Delivery $delivery): bool
    {
        $order = $delivery->getRelationValue('order') ?? $delivery->order()->first();

        if ($order === null) {
            return false;
        }

        $branch = Branch::withTrashed()->find($order->getAttribute('branch_id'));
        $city = $branch === null ? null : City::query()->find($branch->getAttribute('city_id'));
        $forCity = $city?->getAttribute('proof_photo_required');

        return $forCity === null ? (bool) config('handover.proof_photo.required', false) : (bool) $forCity;
    }

    public function hasPhoto(Delivery $delivery): bool
    {
        return $delivery->getAttribute('proof_photo_path') !== null;
    }

    /**
     * Keep the driver's photo of this hand-over. A new photo replaces the
     * last one, whose file is removed.
     */
    public function store(Delivery $delivery, Driver $driver, UploadedFile $photo): Delivery
    {
        $bytes = $this->clean($photo);
        $path = "deliveries/{$delivery->public_id}/proof-".Str::uuid().'.jpg.enc';
        Storage::disk('documents')->put($path, Crypt::encryptString($bytes));

        try {
            [$updated, $previous] = DB::transaction(function () use ($delivery, $driver, $path): array {
                /** @var Delivery $locked */
                $locked = Delivery::query()->whereKey($delivery->getKey())->lockForUpdate()->firstOrFail();

                if ($locked->driver_id !== $driver->id) {
                    throw DomainException::of(ErrorCode::NotFound);
                }

                $stage = $locked->getAttribute('stage');

                if (! $stage instanceof DeliveryStage || ! in_array($stage, self::STAGES, true)) {
                    throw DomainException::of(ErrorCode::InvalidStageTransition, [
                        'from' => $stage instanceof DeliveryStage ? $stage->value : (string) $stage,
                        'hint' => __('Take the photo when you hand the order over.'),
                    ]);
                }

                $previous = $locked->getAttribute('proof_photo_path');
                $locked->forceFill([
                    'proof_photo_path' => $path,
                    'proof_photo_taken_at' => now(),
                    'proof_photo_removed_at' => null,
                ])->save();

                return [$locked, $previous];
            });
        } catch (\Throwable $e) {
            Storage::disk('documents')->delete($path);

            throw $e;
        }

        if (is_string($previous) && $previous !== $path) {
            Storage::disk('documents')->delete($previous);
        }

        return $updated;
    }

    /** The photo itself, decrypted, for the signed link. */
    public function bytes(Delivery $delivery): string
    {
        $path = $delivery->getAttribute('proof_photo_path');
        $stored = is_string($path) ? Storage::disk('documents')->get($path) : null;

        if ($stored === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return Crypt::decryptString($stored);
    }

    /**
     * Delete photos past the retention period, counted from the end of the
     * delivery. Photos on the orders listed (an open dispute) are kept. The
     * delivery keeps the time the photo was taken and when it was removed.
     *
     * @param  list<int>  $keepOrderIds
     */
    public function prune(array $keepOrderIds = []): int
    {
        $days = max(1, (int) config('retention.delivery_proof_photos_days', 90));
        $removed = 0;

        Delivery::query()
            ->whereNotNull('proof_photo_path')
            ->whereRaw('coalesce(delivered_at, cancelled_at, updated_at) < ?', [now()->subDays($days)])
            ->when($keepOrderIds !== [], fn ($q) => $q->whereNotIn('order_id', $keepOrderIds))
            // By id, not by page: each row leaves the filter as it is
            // handled, and offset paging would skip every other page.
            ->lazyById(500)
            ->each(function (Delivery $delivery) use (&$removed): void {
                $path = (string) $delivery->getAttribute('proof_photo_path');
                Storage::disk('documents')->delete($path);
                $delivery->forceFill(['proof_photo_path' => null, 'proof_photo_removed_at' => now()])->save();
                $removed++;
            });

        return $removed;
    }

    /**
     * Decode, check, scale and re-encode an upload as a JPEG.
     *
     * Re-encoding keeps the pixels and nothing else: EXIF (GPS position,
     * camera, time), XMP and any embedded payload are gone.
     */
    private function clean(UploadedFile $photo): string
    {
        $size = @getimagesize((string) $photo->getRealPath());

        if ($size === false || ! in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true) || $size[0] < 1 || $size[1] < 1) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'photo' => [__('Upload a photo (JPEG, PNG or WebP).')],
            ]);
        }

        if ($size[0] * $size[1] > self::MAX_PIXELS) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'photo' => [__('That photograph is too large. Use one under 16 megapixels.')],
            ]);
        }

        $image = @imagecreatefromstring((string) file_get_contents((string) $photo->getRealPath()));

        if (! $image instanceof GdImage) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'photo' => [__('That file could not be read as a photograph.')],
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
