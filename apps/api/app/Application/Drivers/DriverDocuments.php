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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Identity papers a driver sends for review.
 *
 * Stored on the private `documents` disk under a random name - never a public
 * URL, never the uploaded filename, which can itself carry a name or an ID
 * number. A new upload of the same type supersedes an earlier one still
 * waiting for review, so a reviewer sees the latest photo rather than three
 * blurry attempts. Uploading is open while the driver is pending or was
 * rejected; an approved driver's papers change through support, not the app.
 */
final class DriverDocuments
{
    public const TYPES = ['id_card', 'licence', 'insurance', 'photo'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function upload(Driver $driver, string $type, UploadedFile $file): DriverDocument
    {
        if (! in_array($driver->kyc_status, [KycStatus::Pending, KycStatus::Rejected], true)) {
            throw DomainException::of(ErrorCode::Forbidden, message: __('Your documents have already been approved. Contact support to change them.'));
        }

        $extension = match ($file->getMimeType()) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'application/pdf' => 'pdf',
            default => throw DomainException::of(ErrorCode::ValidationFailed, [
                'file' => [__('Upload a photo (JPEG or PNG) or a PDF.')],
            ]),
        };

        $path = "drivers/{$driver->public_id}/".Str::uuid().".{$extension}";
        Storage::disk('documents')->putFileAs(dirname($path), $file, basename($path));

        try {
            return DB::transaction(function () use ($driver, $type, $path): DriverDocument {
                DriverDocument::where('driver_id', $driver->id)
                    ->where('type', $type)
                    ->where('status', 'pending')
                    ->update(['status' => 'superseded']);

                $document = DriverDocument::create([
                    'driver_id' => $driver->id,
                    'type' => $type,
                    'file_path' => $path,
                    'status' => 'pending',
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
    public function open(DriverDocument $document, User $reviewer): StreamedResponse
    {
        $this->audit->record('driver.document_viewed', $document, $reviewer, after: ['type' => $document->type]);

        return Storage::disk('documents')->response(
            $document->file_path,
            "{$document->type}.".pathinfo($document->file_path, PATHINFO_EXTENSION),
            ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'],
        );
    }
}
