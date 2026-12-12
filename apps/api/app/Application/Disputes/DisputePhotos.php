<?php

declare(strict_types=1);

namespace App\Application\Disputes;

use App\Application\Audit\AuditLogger;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Dispute;
use App\Models\DisputePhoto;
use App\Models\User;
use App\Support\Files\PrivatePhotos;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * Photos on a customer's problem report (HungerStation plan S2).
 *
 * Kept the way proof-of-delivery photos are (App\Support\Files\
 * PrivatePhotos): re-encoded as a JPEG without its metadata, encrypted on
 * the private documents disk, and shown only through a link signed for a
 * few minutes (to the customer who sent it) or the admin console's own
 * authenticated route, where each view is audited. Deleted
 * retention.dispute_photos_days after the report is closed.
 *
 * Only the person who opened the report adds photos, and only while it is
 * open: a closed report is not reopened by a picture.
 */
final class DisputePhotos
{
    public function __construct(
        private readonly PrivatePhotos $photos,
        private readonly AuditLogger $audit,
    ) {}

    public static function maxPerReport(): int
    {
        return max(1, (int) config('support.dispute_photos.max_per_report', 3));
    }

    public static function maxKilobytes(): int
    {
        return max(256, (int) config('support.dispute_photos.max_kilobytes', 8192));
    }

    public function add(Dispute $dispute, User $sender, UploadedFile $photo): DisputePhoto
    {
        if ((int) $dispute->getAttribute('opened_by') !== (int) $sender->id) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $path = "disputes/{$dispute->getAttribute('public_id')}/photo-".Str::uuid().'.jpg.enc';
        $kept = $this->photos->keep($photo, $path);

        try {
            return DB::transaction(function () use ($dispute, $sender, $path, $kept): DisputePhoto {
                /** @var Dispute $locked */
                $locked = Dispute::query()->whereKey($dispute->getKey())->lockForUpdate()->firstOrFail();

                if (in_array($locked->getAttribute('status'), ['resolved', 'rejected'], true)) {
                    throw DomainException::of(ErrorCode::DisputeNotAllowed, ['reason' => 'closed'], __('This report is closed. Send us a message if you still need help.'));
                }

                if (DisputePhoto::query()->where('dispute_id', $locked->getKey())->count() >= self::maxPerReport()) {
                    throw DomainException::of(ErrorCode::ValidationFailed, [
                        'photo' => [__('A report can carry up to :count photos.', ['count' => self::maxPerReport()])],
                    ]);
                }

                $added = DisputePhoto::create([
                    'dispute_id' => $locked->getKey(),
                    'path' => $path,
                    'width' => $kept['width'],
                    'height' => $kept['height'],
                    'size_bytes' => $kept['size_bytes'],
                ]);

                $this->audit->record('dispute.photo_added', $locked, $sender, null, null, ['photo' => $added->getAttribute('public_id')]);

                return $added;
            });
        } catch (\Throwable $e) {
            $this->photos->delete($path);

            throw $e;
        }
    }

    /**
     * A photo sent with the problem as the report is opened (the app's "help
     * from the order"; the report was just made by this customer, so no
     * owner or count check beyond the request's own). Errors name $field.
     */
    public function store(Dispute $dispute, UploadedFile $photo, string $field = 'photos'): DisputePhoto
    {
        $path = "disputes/{$dispute->getAttribute('public_id')}/photo-".Str::uuid().'.jpg.enc';
        $kept = $this->photos->keep($photo, $path, $field);

        try {
            return DisputePhoto::create([
                'dispute_id' => $dispute->getKey(),
                'path' => $path,
                'width' => $kept['width'],
                'height' => $kept['height'],
                'size_bytes' => $kept['size_bytes'],
            ]);
        } catch (\Throwable $e) {
            $this->photos->delete($path);

            throw $e;
        }
    }

    /** The photo itself, decrypted. */
    public function bytes(DisputePhoto $photo): string
    {
        $path = $photo->getAttribute('path');

        return $this->photos->read(is_string($path) ? $path : null);
    }

    /**
     * A report's photos as the customer who sent them sees them: a link to
     * each that works for a few minutes, signed on the path and put on the
     * API's public address, as the proof-of-delivery photo is.
     *
     * @return list<array{id: string, url: ?string, expires_at: ?string, removed: bool}>
     */
    public function forCustomer(Dispute $dispute): array
    {
        return $this->of($dispute)->map(fn (DisputePhoto $p): array => self::present($p))->values()->all();
    }

    /**
     * One photo as the customer's app shows it: a link signed on the path and
     * put on the API's public address, working for a few minutes. No link
     * once the file was removed.
     *
     * @return array{id: string, url: ?string, expires_at: ?string, removed: bool}
     */
    public static function present(DisputePhoto $photo): array
    {
        $expires = now()->addMinutes(max(1, (int) config('support.dispute_photos.link_minutes', 5)));
        $kept = $photo->getAttribute('path') !== null;

        return [
            'id' => (string) $photo->getAttribute('public_id'),
            'url' => $kept ? rtrim((string) config('app.url'), '/').URL::temporarySignedRoute(
                'files.dispute-photo', $expires, ['photo' => $photo->getAttribute('public_id')], absolute: false,
            ) : null,
            'expires_at' => $kept ? $expires->toIso8601String() : null,
            'removed' => ! $kept,
        ];
    }

    /**
     * For the admin console: no link (its server calls the API on an
     * internal host), it fetches each photo through its own route.
     *
     * @return list<array{id: string, size_bytes: int, width: ?int, height: ?int, added_at: ?string, created_at: ?string, removed_at: ?string, removed: bool}>
     */
    public function forStaff(Dispute $dispute): array
    {
        return $this->of($dispute)->map(function (DisputePhoto $p): array {
            $added = $p->getAttribute('created_at')?->toIso8601String();
            $width = $p->getAttribute('width');
            $height = $p->getAttribute('height');

            return [
                'id' => (string) $p->getAttribute('public_id'),
                'size_bytes' => (int) $p->getAttribute('size_bytes'),
                'width' => $width === null ? null : (int) $width,
                'height' => $height === null ? null : (int) $height,
                'added_at' => $added,
                'created_at' => $added,
                'removed_at' => $p->getAttribute('removed_at')?->toIso8601String(),
                'removed' => $p->getAttribute('path') === null,
            ];
        })->values()->all();
    }

    /** One photo of one report, for an administrator; the view is audited. */
    public function openForStaff(Dispute $dispute, string $photoId, User $viewer): string
    {
        $photo = DisputePhoto::query()->where('dispute_id', $dispute->getKey())->where('public_id', $photoId)->first();

        if ($photo === null || $photo->getAttribute('path') === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $this->audit->record('dispute.photo_viewed', $dispute, $viewer, null, null, ['photo' => $photoId]);

        return $this->bytes($photo);
    }

    /**
     * Delete the files of photos on reports closed longer ago than the
     * retention period. The rows stay, with when the file was removed.
     */
    public function prune(): int
    {
        $days = max(1, (int) config('retention.dispute_photos_days', 90));
        $removed = 0;

        DisputePhoto::query()
            ->whereNotNull('path')
            ->whereHas('dispute', fn ($q) => $q->whereIn('status', ['resolved', 'rejected'])->where('resolved_at', '<', now()->subDays($days)))
            ->lazyById(500)
            ->each(function (DisputePhoto $photo) use (&$removed): void {
                $this->photos->delete((string) $photo->getAttribute('path'));
                $photo->forceFill(['path' => null, 'removed_at' => now()])->save();
                $removed++;
            });

        return $removed;
    }

    /** @return Collection<int, DisputePhoto> */
    private function of(Dispute $dispute): Collection
    {
        $photos = $dispute->relationLoaded('photos')
            ? $dispute->getRelation('photos')
            : DisputePhoto::query()->where('dispute_id', $dispute->getKey())->orderBy('id')->get();

        return collect($photos->all());
    }
}
