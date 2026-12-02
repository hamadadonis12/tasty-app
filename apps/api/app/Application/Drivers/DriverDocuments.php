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

        /*
         * Encrypted with APP_KEY before it is stored, so a copy of the bucket
         * or the disk - a misconfigured policy, a leaked backup - is noise
         * without the application's key. The extension is kept only to know
         * the type when it is served.
         */
        $path = "drivers/{$driver->public_id}/".Str::uuid().".{$extension}.enc";
        Storage::disk('documents')->put($path, Crypt::encryptString((string) file_get_contents($file->getRealPath())));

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
    public function open(DriverDocument $document, User $reviewer): Response
    {
        $this->audit->record('driver.document_viewed', $document, $reviewer, after: ['type' => $document->type]);

        $stored = Storage::disk('documents')->get($document->file_path);
        $encrypted = str_ends_with($document->file_path, '.enc');
        $extension = pathinfo(preg_replace('/\.enc$/', '', $document->file_path), PATHINFO_EXTENSION);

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
