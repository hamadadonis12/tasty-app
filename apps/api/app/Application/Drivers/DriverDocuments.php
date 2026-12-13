<?php

declare(strict_types=1);

namespace App\Application\Drivers;

use App\Application\Audit\AuditLogger;
use App\Domain\Drivers\KycStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Driver;
use App\Models\DriverDocument;
use App\Models\User;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Identity papers a driver sends for review.
 *
 * Stored encrypted on the private `documents` disk under a random name -
 * never a public URL, never the uploaded filename, which can itself carry a
 * name or an ID number. A new upload of the same type supersedes an earlier one still
 * waiting for review, so a reviewer sees the latest photo rather than three
 * blurry attempts. Uploading is open while the driver is pending or was
 * rejected; an approved driver's papers change through support, not the app.
 */
final class DriverDocuments
{
    /** Uploads a driver may make in one day: every document, several times over. */
    public const DAILY_UPLOADS = 20;

    public const TYPES = ['id_card', 'licence', 'insurance', 'photo'];

    /** A document type in a sentence, in the reader's language. */
    public static function typeName(string $type): string
    {
        return match ($type) {
            'id_card' => __('identity card'),
            'licence' => __('driving licence'),
            'insurance' => __('insurance'),
            'photo' => __('photo'),
            default => $type,
        };
    }

    public function __construct(private readonly AuditLogger $audit) {}

    public function upload(Driver $driver, string $type, UploadedFile $file, ?string $expiresOn = null): DriverDocument
    {
        /*
         * An approved driver may still send a renewal of a document that
         * expires (audit G-121): that is how they stay on the road. Anything
         * else about an approved account goes through support.
         */
        $renewal = $driver->getAttribute('kyc_status') === KycStatus::Approved
            && in_array($type, (array) config('dispatch.expiring_documents', []), true);

        if (! $renewal && ! in_array($driver->kyc_status, [KycStatus::Pending, KycStatus::Rejected], true)) {
            throw DomainException::of(ErrorCode::Forbidden, message: __('Your documents have already been approved. Contact support to change them.'));
        }

        /*
         * A daily cap per driver (audit NF-039). Any self-registered pending
         * driver could otherwise upload 8 MB files without end.
         */
        $today = DriverDocument::where('driver_id', $driver->id)->where('created_at', '>=', now()->startOfDay())->count();
        if ($today >= self::DAILY_UPLOADS) {
            throw DomainException::of(ErrorCode::RateLimited, message: __('You have sent many documents today. Try again tomorrow.'));
        }

        $extension = match ($file->getMimeType()) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'application/pdf' => 'pdf',
            default => throw DomainException::of(ErrorCode::ValidationFailed, [
                'file' => [__('Upload a photo (JPEG or PNG) or a PDF.')],
            ]),
        };

        /*
         * Encrypted with APP_KEY before it is stored, so a copy of the bucket
         * or the disk - a misconfigured policy, a leaked backup - is noise
         * without the application's key. The extension is kept only to know
         * the type when it is served.
         */
        $path = "drivers/{$driver->public_id}/".Str::uuid().".{$extension}.enc";
        Storage::disk('documents')->put($path, Crypt::encryptString((string) file_get_contents($file->getRealPath())));

        try {
            return DB::transaction(function () use ($driver, $type, $path, $expiresOn): DriverDocument {
                $replaced = DriverDocument::where('driver_id', $driver->id)
                    ->where('type', $type)
                    ->where('status', 'pending');

                /*
                 * A replaced file is deleted once the new one is saved (audit
                 * NF-039). It was only marked superseded and kept forever:
                 * identity papers nobody would review again.
                 */
                $oldFiles = (clone $replaced)->pluck('file_path')->filter()->values()->all();
                $replaced->update(['status' => 'superseded', 'file_path' => null, 'file_removed_at' => now()]);
                DB::afterCommit(fn () => Storage::disk('documents')->delete($oldFiles));

                $document = DriverDocument::create([
                    'driver_id' => $driver->id,
                    'type' => $type,
                    'file_path' => $path,
                    'status' => 'pending',
                    // As the driver read it off the card; confirmed or
                    // corrected by the administrator who approves it.
                    'expires_on' => $expiresOn,
                ]);

                $this->audit->record('driver.document_uploaded', $document, after: ['type' => $type]);

                return $document;
            });
        } catch (\Throwable $e) {
            // No row points at it, so nothing would ever clean it up.
            Storage::disk('documents')->delete($path);

            throw $e;
        }
    }

    /**
     * The file itself, for a reviewer. Every opening is written to the audit
     * trail: looking at someone's identity papers is an act worth recording.
     */
    /**
     * An administrator decides one document (audit G-121): a renewal sent by
     * an approved driver, or a correction of an expiry date.
     *
     * Approving a renewal replaces the document it renews, and a driver who
     * was off the road because of it can go online again. Documents that
     * expire need a date to be approved.
     */
    public function review(DriverDocument $document, string $decision, ?string $expiresOn, ?string $note, User $reviewer): DriverDocument
    {
        $expiring = in_array($document->type, (array) config('dispatch.expiring_documents', []), true);
        $expiresOn ??= $document->getAttribute('expires_on')?->format('Y-m-d');

        if ($decision === 'approved' && $expiring && $expiresOn === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'expires_on' => [__('Enter the date this document expires.')],
            ]);
        }

        if ($decision === 'approved' && $expiresOn !== null && $expiresOn < DocumentExpiry::today()->toDateString()) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'expires_on' => [__('This document has already expired.')],
            ]);
        }

        return DB::transaction(function () use ($document, $decision, $expiresOn, $note, $reviewer): DriverDocument {
            $document = DriverDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();
            $before = ['status' => $document->status, 'expires_on' => $document->getAttribute('expires_on')?->format('Y-m-d')];

            if (! in_array($document->status, ['pending', 'approved'], true)) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'hint' => __('This document was replaced or rejected and can no longer be decided.'),
                ]);
            }

            // Nobody accepts a paper they have not looked at (staging
            // report, S7).
            if ($decision === 'approved' && $document->status === 'pending' && $document->getAttribute('opened_at') === null) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'decision' => [__('Open the document and look at it before accepting it.')],
                ]);
            }

            if ($decision === 'approved') {
                // The one it renews steps aside.
                DriverDocument::query()
                    ->where('driver_id', $document->driver_id)
                    ->where('type', $document->type)
                    ->where('status', 'approved')
                    ->where('id', '!=', $document->id)
                    ->update(['status' => 'superseded', 'updated_at' => now()]);
            }

            $document->forceFill([
                'status' => $decision,
                'expires_on' => $expiresOn,
                'review_note' => $note,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
            ])->save();

            $this->audit->record('driver.document_'.$decision, $document, $reviewer, $note, before: $before, after: [
                'status' => $decision,
                'expires_on' => $expiresOn,
            ]);

            return $document;
        });
    }

    /**
     * Delete identity document files a set time after the review decision
     * (tracker G-71; config/retention.php, docs/ops/data-retention.md).
     *
     * - rejected or replaced: `driver_documents_rejected_days` after the
     *   decision (or the replacement);
     * - approved: kept while the driver works under it; deleted
     *   `driver_documents_expired_days` after it expired, or
     *   `driver_documents_ended_days` after the driver was turned down or
     *   their account was deleted.
     *
     * A pending document is never touched: it is waiting for a person. The
     * row stays, with the path emptied and file_removed_at set; each
     * removal is written to the audit trail, with the rule that applied.
     *
     * @return array<string, int> files removed, by rule
     */
    public function prune(): array
    {
        $rejectedDays = max(1, (int) config('retention.driver_documents_rejected_days', 30));
        $expiredDays = max(1, (int) config('retention.driver_documents_expired_days', 90));
        $endedDays = max(1, (int) config('retention.driver_documents_ended_days', 90));

        $rules = [
            'decided' => DriverDocument::query()
                ->whereIn('status', ['rejected', 'superseded'])
                // The last change is the decision, or the replacement of an
                // approved document by its renewal.
                ->where('updated_at', '<', now()->subDays($rejectedDays)),
            'expired' => DriverDocument::query()
                ->where('status', 'approved')
                ->whereNotNull('expires_on')
                ->where('expires_on', '<', DocumentExpiry::today()->subDays($expiredDays)->toDateString()),
            'driver_ended' => DriverDocument::query()
                ->whereIn('status', ['approved', 'pending'])
                ->whereHas('driver', fn ($d) => $d
                    ->where(fn ($q) => $q
                        ->where(fn ($r) => $r->where('kyc_status', KycStatus::Rejected->value)->where('kyc_decided_at', '<', now()->subDays($endedDays)))
                        ->orWhereHas('user', fn ($u) => $u->where('account_deleted_at', '<', now()->subDays($endedDays))))),
        ];

        $removed = [];

        foreach ($rules as $rule => $query) {
            $removed[$rule] = 0;

            $query->whereNull('file_removed_at')
                // By id: each row leaves the filter as it is handled.
                ->lazyById(200)
                ->each(function (DriverDocument $document) use ($rule, &$removed): void {
                    $path = $document->file_path;

                    DB::transaction(function () use ($document, $rule): void {
                        $document->forceFill(['file_path' => null, 'file_removed_at' => now()])->save();
                        $this->audit->record('driver.document_file_removed', $document, reason: 'retention:'.$rule, after: [
                            'type' => $document->type,
                            'status' => $document->status,
                        ]);
                    });

                    // After the row says it is gone: a file left behind by a
                    // failed delete is harmless; a row pointing at nothing is
                    // what the reviewer screen already handles.
                    if ($path !== null && $path !== '') {
                        Storage::disk('documents')->delete($path);
                    }

                    $removed[$rule]++;
                });
        }

        return $removed;
    }

    public function open(DriverDocument $document, User $reviewer): Response
    {
        $this->audit->record('driver.document_viewed', $document, $reviewer, after: ['type' => $document->type]);

        $path = $document->file_path;
        $stored = $path === null ? null : Storage::disk('documents')->get($path);

        // A replaced document's file is deleted when the new one arrives, and
        // every file a set time after the decision (G-71).
        if ($path === null || $stored === null) {
            throw DomainException::of(ErrorCode::NotFound, message: __('This document was replaced and its file removed.'));
        }

        // The first time someone sees the file is what lets the document be
        // accepted (staging report, S7).
        if ($document->getAttribute('opened_at') === null) {
            DriverDocument::query()->whereKey($document->getKey())->whereNull('opened_at')
                ->update(['opened_at' => now(), 'opened_by' => $reviewer->id, 'updated_at' => now()]);
        }
        $encrypted = str_ends_with($path, '.enc');
        $extension = pathinfo((string) preg_replace('/\.enc$/', '', $path), PATHINFO_EXTENSION);

        return new Response($encrypted ? Crypt::decryptString($stored) : $stored, 200, [
            'Content-Type' => match ($extension) {
                'jpg' => 'image/jpeg',
                'png' => 'image/png',
                'pdf' => 'application/pdf',
                default => 'application/octet-stream',
            },
            'Content-Disposition' => "inline; filename=\"{$document->type}.{$extension}\"",
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
