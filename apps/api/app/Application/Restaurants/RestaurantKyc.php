<?php

declare(strict_types=1);

namespace App\Application\Restaurants;

use App\Application\Audit\AuditLogger;
use App\Application\Monitoring\SentEmails;
use App\Application\Realtime\EventBus;
use App\Domain\Restaurants\RestaurantStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Mail\RestaurantComplianceNotice;
use App\Models\Restaurant;
use App\Models\RestaurantDocument;
use App\Models\RestaurantUser;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * A restaurant's papers (close-out A5), on the model of the drivers' (G-121).
 *
 * - The owner uploads them in the portal: RCCM (trade register), Id.Nat
 *   (national identification), NIF (tax number), the owner's identity
 *   document, and a health permit when the restaurant has one.
 * - Files are encrypted with the application's key and stored under a
 *   random name on the private documents disk; the path is encrypted too.
 * - An administrator approves or refuses each one. A refusal carries a
 *   reason, which the owner sees and receives by email.
 * - Documents that expire (the owner's ID, the health permit) need a date to
 *   be approved; the owner is reminded 30, 7 and 1 days before, once per
 *   step, and when it has expired.
 * - Files are deleted a set time after the decision (config/retention.php).
 *
 * The restaurant may go live only when the four required papers are
 * approved and in date, the contract in force is accepted and a payout
 * account is verified: readyToGoLive(), the "compliance" step of the setup
 * checklist (RestaurantOnboarding).
 *
 * A live restaurant whose paper expires is not switched off automatically:
 * that would cancel customers' orders over an administrative matter. The
 * owner is warned, and administrators see it in the review queue
 * ("Expired or expiring"), where they decide.
 */
final class RestaurantKyc
{
    public const TYPES = ['rccm', 'id_nat', 'nif', 'owner_id', 'health_permit'];

    /** Needed to go live. The health permit is optional. */
    public const REQUIRED = ['rccm', 'id_nat', 'nif', 'owner_id'];

    /** Documents that carry an expiry date, given when they are approved. */
    public const EXPIRING = ['owner_id', 'health_permit'];

    /** Reminder steps: notice name => days before expiry. */
    public const STEPS = ['days_30' => 30, 'days_7' => 7, 'days_1' => 1];

    /** Uploads one restaurant may make in a day: every paper, several times over. */
    public const DAILY_UPLOADS = 20;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly RestaurantContracts $contracts,
        private readonly RestaurantPayoutAccounts $payouts,
    ) {}

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now('Africa/Kinshasa')->startOfDay();
    }

    // --- Going live --------------------------------------------------------

    /** The four required papers approved and in date. */
    public function approved(Restaurant $restaurant): bool
    {
        return $this->missing($restaurant) === [];
    }

    /**
     * Required papers that are not approved, or have expired.
     *
     * @return list<string>
     */
    public function missing(Restaurant $restaurant): array
    {
        $current = $this->current($restaurant);
        $today = self::today()->toDateString();

        return array_values(array_filter(self::REQUIRED, function (string $type) use ($current, $today): bool {
            $document = $current->get($type);
            $expiresOn = $document?->getAttribute('expires_on');

            return $document === null || ($expiresOn !== null && $expiresOn->format('Y-m-d') < $today);
        }));
    }

    /**
     * What stands between the restaurant and going live (close-out A5):
     * approved papers, the contract in force accepted, a verified payout
     * account. Used by the setup checklist and the compliance page.
     */
    public function readyToGoLive(Restaurant $restaurant): bool
    {
        return $this->approved($restaurant)
            && ! $this->contracts->mustAccept($restaurant)
            && $this->payouts->hasVerified($restaurant);
    }

    /**
     * Everything the owner's Compliance page and the console show about one
     * restaurant. Payout numbers are masked.
     *
     * @return array<string, mixed>
     */
    public function overview(Restaurant $restaurant): array
    {
        $contract = $this->contracts->inForce($restaurant);
        $acceptance = $contract === null ? null : $this->contracts->acceptanceOf($restaurant, $contract);
        $last = $this->contracts->lastAccepted($restaurant);
        $missingDocuments = $this->missing($restaurant);
        $mustAccept = $this->contracts->mustAccept($restaurant);
        $payout = $this->payouts->summary($restaurant);

        return [
            'restaurant' => ['id' => $restaurant->public_id, 'name' => $restaurant->name],
            'ready' => $missingDocuments === [] && ! $mustAccept && $payout['verified'],
            // What is left, in the order the owner works through it.
            'missing' => array_values(array_filter([
                $missingDocuments === [] ? null : 'documents',
                $mustAccept ? 'contract' : null,
                $payout['verified'] ? null : 'payout_account',
            ])),
            'documents' => $this->summary($restaurant),
            'missing_documents' => $missingDocuments,
            'contract' => [
                'in_force' => $contract === null ? null : RestaurantContracts::present($contract),
                'must_accept' => $mustAccept,
                'accepted_at' => $acceptance?->accepted_at->toIso8601String(),
                'last_accepted_version' => $last?->contract?->version,
                'last_accepted_at' => $last?->accepted_at->toIso8601String(),
            ],
            'payout_account' => $payout,
        ];
    }

    // --- Documents ---------------------------------------------------------

    /**
     * The approved document in force for each type: the newest approved one.
     *
     * @return Collection<string, RestaurantDocument>
     */
    public function current(Restaurant $restaurant): Collection
    {
        return RestaurantDocument::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('status', 'approved')
            ->orderByDesc('reviewed_at')
            ->orderByDesc('id')
            ->get()
            ->unique('type')
            ->keyBy('type');
    }

    /** @return Collection<int, RestaurantDocument> every document, newest first */
    public function history(Restaurant $restaurant): Collection
    {
        return RestaurantDocument::query()->where('restaurant_id', $restaurant->id)->orderByDesc('id')->get();
    }

    /**
     * The owner sends a paper. A new upload of the same type replaces one
     * still waiting for review (its file is deleted), so a reviewer sees the
     * latest scan. Allowed at any time: a renewal is sent the same way.
     */
    public function upload(Restaurant $restaurant, User $owner, string $type, UploadedFile $file, ?string $expiresOn, ?string $reference): RestaurantDocument
    {
        if (! in_array($type, self::TYPES, true)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['type' => [__('Choose which document this is.')]]);
        }

        $today = RestaurantDocument::query()->where('restaurant_id', $restaurant->id)->where('created_at', '>=', now()->startOfDay())->count();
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

        // Encrypted before it is stored: a copy of the disk or bucket is
        // noise without the application's key.
        $path = "restaurants/{$restaurant->public_id}/".Str::uuid().".{$extension}.enc";
        Storage::disk('documents')->put($path, Crypt::encryptString((string) file_get_contents($file->getRealPath())));

        try {
            return DB::transaction(function () use ($restaurant, $owner, $type, $path, $expiresOn, $reference): RestaurantDocument {
                $replaced = RestaurantDocument::query()
                    ->where('restaurant_id', $restaurant->id)
                    ->where('type', $type)
                    ->where('status', 'pending')
                    ->lockForUpdate()
                    ->get();

                $oldFiles = $replaced->pluck('file_path')->filter()->values()->all();
                foreach ($replaced as $old) {
                    $old->forceFill(['status' => 'superseded', 'file_path' => null, 'file_removed_at' => now()])->save();
                }
                DB::afterCommit(fn () => Storage::disk('documents')->delete($oldFiles));

                $document = RestaurantDocument::create([
                    'restaurant_id' => $restaurant->id,
                    'type' => $type,
                    'file_path' => $path,
                    'reference' => $reference === null || trim($reference) === '' ? null : mb_substr(trim($reference), 0, 80),
                    'status' => 'pending',
                    // As the owner read it off the paper; confirmed or
                    // corrected by the administrator who approves it.
                    'expires_on' => $expiresOn,
                    'uploaded_by_user_id' => $owner->id,
                ]);

                $this->audit->record('restaurant.document_uploaded', $document, $owner, after: ['type' => $type]);

                return $document;
            });
        } catch (Throwable $e) {
            // No row points at it, so nothing would ever clean it up.
            Storage::disk('documents')->delete($path);

            throw $e;
        }
    }

    /**
     * An administrator decides one document. Approving replaces the one it
     * renews; refusing needs a reason the owner can act on.
     */
    public function review(RestaurantDocument $document, string $decision, ?string $expiresOn, ?string $reason, User $reviewer): RestaurantDocument
    {
        $reason = $reason === null ? null : trim($reason);
        $expiresOn ??= $document->getAttribute('expires_on')?->format('Y-m-d');

        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['decision' => [__('Approve or refuse the document.')]]);
        }

        if ($decision === 'rejected' && ($reason === null || $reason === '')) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['reason' => [__('Say why the document is refused, so the owner can send the right one.')]]);
        }

        if ($decision === 'approved' && in_array($document->type, self::EXPIRING, true) && $expiresOn === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['expires_on' => [__('Enter the date this document expires.')]]);
        }

        if ($decision === 'approved' && $expiresOn !== null && $expiresOn < self::today()->toDateString()) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['expires_on' => [__('This document has already expired.')]]);
        }

        $decided = DB::transaction(function () use ($document, $decision, $expiresOn, $reason, $reviewer): RestaurantDocument {
            $locked = RestaurantDocument::query()->whereKey($document->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== 'pending') {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'from' => $locked->status,
                    'hint' => __('This document was already decided or replaced.'),
                ]);
            }

            if ($decision === 'approved') {
                // The one it renews steps aside.
                RestaurantDocument::query()
                    ->where('restaurant_id', $locked->restaurant_id)
                    ->where('type', $locked->type)
                    ->where('status', 'approved')
                    ->update(['status' => 'superseded', 'updated_at' => now()]);
            }

            $locked->forceFill([
                'status' => $decision,
                'expires_on' => $expiresOn,
                'review_note' => $reason === '' ? null : $reason,
                'reviewed_by_user_id' => $reviewer->id,
                'reviewed_at' => now(),
            ])->save();

            $this->audit->record('restaurant.document_'.$decision, $locked, $reviewer, $reason, before: ['status' => 'pending'], after: [
                'type' => $locked->type,
                'status' => $decision,
                'expires_on' => $expiresOn,
            ]);

            return $locked;
        });

        $restaurant = Restaurant::query()->find($decided->restaurant_id);
        if ($restaurant !== null) {
            $this->notifyOwners($restaurant, ...($decision === 'approved'
                ? [EventBus::translatable('A document was approved'), [EventBus::translatable('TastyLife approved your :document.')]]
                : [EventBus::translatable('A document was not accepted'), [
                    EventBus::translatable('TastyLife could not accept your :document.'),
                    EventBus::translatable('Reason: :reason'),
                    EventBus::translatable('Upload a new one on the Compliance page.'),
                ]]), replace: ['document_type' => $decided->type, 'reason' => (string) $reason]);
        }

        return $decided;
    }

    /**
     * The file itself, for a reviewer. Every opening is in the audit trail.
     */
    public function open(RestaurantDocument $document, User $reviewer): Response
    {
        $this->audit->record('restaurant.document_viewed', $document, $reviewer, after: ['type' => $document->type]);

        $path = $document->file_path;
        $stored = $path === null ? null : Storage::disk('documents')->get($path);

        if ($path === null || $stored === null) {
            throw DomainException::of(ErrorCode::NotFound, message: __('This document was replaced and its file removed.'));
        }

        $extension = pathinfo((string) preg_replace('/\.enc$/', '', $path), PATHINFO_EXTENSION);

        return new Response(Crypt::decryptString($stored), 200, [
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

    /**
     * Each paper as the owner and the console see it: the one in force, one
     * waiting for review, and the last refusal with its reason.
     *
     * @return list<array<string, mixed>>
     */
    public function summary(Restaurant $restaurant): array
    {
        $current = $this->current($restaurant);
        $all = $this->history($restaurant);
        $today = self::today();

        return array_map(function (string $type) use ($current, $all, $today): array {
            $inForce = $current->get($type);
            $pending = $all->first(fn (RestaurantDocument $d): bool => $d->type === $type && $d->status === 'pending');
            $rejected = $all->first(fn (RestaurantDocument $d): bool => $d->type === $type && $d->status === 'rejected');
            // A refusal older than the document now in force is history.
            if ($rejected !== null && $inForce !== null && $rejected->id < $inForce->id) {
                $rejected = null;
            }
            $expiresOn = $inForce?->getAttribute('expires_on');
            $daysLeft = $expiresOn === null ? null : (int) $today->diffInDays(CarbonImmutable::parse($expiresOn->format('Y-m-d'), 'Africa/Kinshasa'), false);

            return [
                'type' => $type,
                'required' => in_array($type, self::REQUIRED, true),
                'expiring' => in_array($type, self::EXPIRING, true),
                'state' => match (true) {
                    $inForce !== null && $daysLeft !== null && $daysLeft < 0 => 'expired',
                    $inForce !== null => 'approved',
                    $pending !== null => 'pending',
                    $rejected !== null => 'rejected',
                    default => 'missing',
                },
                'approved' => $inForce === null ? null : self::present($inForce) + ['days_left' => $daysLeft],
                'pending' => $pending === null ? null : self::present($pending),
                'rejected' => $rejected === null ? null : self::present($rejected),
            ];
        }, self::TYPES);
    }

    /** @return array<string, mixed> */
    public static function present(RestaurantDocument $document): array
    {
        return [
            'id' => $document->public_id,
            'type' => $document->type,
            'status' => $document->status,
            'reference' => $document->reference,
            'expires_on' => $document->getAttribute('expires_on')?->format('Y-m-d'),
            'uploaded_at' => $document->created_at?->toIso8601String(),
            'reviewed_at' => $document->reviewed_at?->toIso8601String(),
            'review_note' => $document->review_note,
            'file_available' => $document->file_path !== null,
        ];
    }

    // --- Daily work --------------------------------------------------------

    /**
     * Expiry reminders: 30, 7 and 1 days before, then once when expired.
     * Returns how many went out.
     *
     * @return array{reminders: int, expired: int}
     */
    public function remindExpiring(): array
    {
        $today = self::today();
        $reminders = 0;
        $expired = 0;

        $documents = RestaurantDocument::query()
            ->where('status', 'approved')
            ->whereNotNull('expires_on')
            ->where('expires_on', '<=', $today->addDays(max(self::STEPS))->toDateString())
            ->with('restaurant')
            ->orderBy('id')
            ->get();

        foreach ($documents as $document) {
            $restaurant = $document->getRelationValue('restaurant');
            if (! $restaurant instanceof Restaurant
                || $restaurant->getAttribute('status') === RestaurantStatus::Closed
                || $this->current($restaurant)->get($document->type)?->id !== $document->id) {
                continue;
            }

            $daysLeft = (int) $today->diffInDays(CarbonImmutable::parse($document->getAttribute('expires_on')->format('Y-m-d'), 'Africa/Kinshasa'), false);
            $replace = ['document_type' => $document->type, 'days' => (string) $daysLeft];

            if ($daysLeft < 0) {
                if ($this->once($document, 'expired')) {
                    $this->notifyOwners($restaurant, EventBus::translatable('A document has expired'), [
                        EventBus::translatable('Your :document has expired.'),
                        EventBus::translatable('Upload the renewed one on the Compliance page.'),
                    ], $replace);
                    $expired++;
                }

                continue;
            }

            // The nearest step reached, so a document approved with 5 days
            // left gets the 7-day reminder once, not the 30-day one too.
            $step = collect(self::STEPS)->filter(fn (int $days): bool => $daysLeft <= $days)->sort()->keys()->first();

            if ($step !== null && $this->once($document, (string) $step)) {
                $this->notifyOwners($restaurant, EventBus::translatable('A document expires soon'), [
                    $daysLeft <= 1
                        ? EventBus::translatable('Your :document expires tomorrow.')
                        : EventBus::translatable('Your :document expires in :days days.'),
                    EventBus::translatable('Upload the renewed one on the Compliance page.'),
                ], $replace);
                $reminders++;
            }
        }

        return ['reminders' => $reminders, 'expired' => $expired];
    }

    /**
     * Delete document files a set time after the decision
     * (config/retention.php):
     *
     * - refused or replaced: `restaurant_documents_rejected_days` after it;
     * - approved: kept while the restaurant works under it; deleted
     *   `restaurant_documents_expired_days` after it expired, or
     *   `restaurant_documents_ended_days` after the restaurant closed.
     *
     * A pending document is never touched. The row stays, with the path
     * emptied; each removal is in the audit trail with the rule that applied.
     *
     * @return array<string, int> files removed, by rule
     */
    public function prune(): array
    {
        $rejectedDays = max(1, (int) config('retention.restaurant_documents_rejected_days', 30));
        $expiredDays = max(1, (int) config('retention.restaurant_documents_expired_days', 90));
        $endedDays = max(1, (int) config('retention.restaurant_documents_ended_days', 90));

        $rules = [
            'decided' => RestaurantDocument::query()
                ->whereIn('status', ['rejected', 'superseded'])
                ->where('updated_at', '<', now()->subDays($rejectedDays)),
            'expired' => RestaurantDocument::query()
                ->where('status', 'approved')
                ->whereNotNull('expires_on')
                ->where('expires_on', '<', self::today()->subDays($expiredDays)->toDateString()),
            // The restaurant's last change is taken as the day it closed.
            'restaurant_ended' => RestaurantDocument::query()
                ->whereIn('status', ['approved', 'pending'])
                ->whereHas('restaurant', fn ($r) => $r->withTrashed()
                    ->where(fn ($q) => $q->where('status', RestaurantStatus::Closed->value)->orWhereNotNull('deleted_at'))
                    ->where('updated_at', '<', now()->subDays($endedDays))),
        ];

        $removed = [];

        foreach ($rules as $rule => $query) {
            $removed[$rule] = 0;

            $query->whereNull('file_removed_at')
                ->lazyById(200)
                ->each(function (RestaurantDocument $document) use ($rule, &$removed): void {
                    $path = $document->file_path;

                    DB::transaction(function () use ($document, $rule): void {
                        $document->forceFill(['file_path' => null, 'file_removed_at' => now()])->save();
                        $this->audit->record('restaurant.document_file_removed', $document, reason: 'retention:'.$rule, after: [
                            'type' => $document->type,
                            'status' => $document->status,
                        ]);
                    });

                    if ($path !== null && $path !== '') {
                        Storage::disk('documents')->delete($path);
                    }

                    $removed[$rule]++;
                });
        }

        return $removed;
    }

    // --- Telling the owner -------------------------------------------------

    /**
     * An email to each owner of the restaurant. A failed send is logged and
     * never undoes the change it reports.
     *
     * @param  list<string>  $lines
     * @param  array<string, string>  $replace
     */
    public function notifyOwners(Restaurant $restaurant, string $subject, array $lines, array $replace = []): void
    {
        $owners = User::query()
            ->whereIn('id', RestaurantUser::query()->where('restaurant_id', $restaurant->id)->where('role', 'owner')->select('user_id'))
            ->whereNull('account_deleted_at')
            ->get(['id', 'name', 'email']);

        // Written in the platform's language by the queue worker; a
        // document's name is put in that language here, not the language of
        // whoever caused the email (an administrator reading in English).
        $locale = (string) config('app.locale');
        if (isset($replace['document_type'])) {
            $replace['document'] = self::typeName($replace['document_type'], $locale);
            unset($replace['document_type']);
        }

        foreach ($owners as $owner) {
            if (trim((string) $owner->email) === '') {
                continue;
            }

            $mail = new RestaurantComplianceNotice(
                name: (string) $owner->name,
                subjectKey: $subject,
                lines: $lines,
                replace: $replace + ['restaurant' => (string) $restaurant->name],
            );

            try {
                Mail::to($owner->email)->locale($locale)->queue($mail);
            } catch (Throwable $e) {
                Log::warning('A restaurant compliance email could not be queued.', [
                    'restaurant_id' => $restaurant->id,
                    'user_id' => $owner->id,
                    'error' => $e->getMessage(),
                ]);
                app(SentEmails::class)->failed((string) $owner->email, 'RestaurantComplianceNotice', $mail->subjectForLog(), $e);
            }
        }
    }

    /** The document's name in a sentence, in the reader's language. */
    public static function typeName(string $type, ?string $locale = null): string
    {
        return (string) match ($type) {
            'rccm' => __('trade register certificate (RCCM)', [], $locale),
            'id_nat' => __('national identification (Id.Nat)', [], $locale),
            'nif' => __('tax number certificate (NIF)', [], $locale),
            'owner_id' => __('owner identity document', [], $locale),
            'health_permit' => __('health permit', [], $locale),
            default => $type,
        };
    }

    /** Remember a notice; false if it was already sent. */
    private function once(RestaurantDocument $document, string $notice): bool
    {
        try {
            DB::transaction(fn () => DB::table('restaurant_document_notices')->insert([
                'restaurant_document_id' => $document->id,
                'notice' => $notice,
                'sent_at' => now(),
            ]));

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }
}
