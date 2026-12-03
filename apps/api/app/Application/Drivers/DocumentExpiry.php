<?php

declare(strict_types=1);

namespace App\Application\Drivers;

use App\Application\Audit\AuditLogger;
use App\Application\Notifications\PushNotifier;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Models\DriverDocument;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Driver documents that run out (audit G-121).
 *
 * A licence or insurance approved once used to stay valid for ever. Now:
 *
 * - each approved document can carry an expiry date (the driver gives it
 *   when uploading, the administrator confirms or corrects it when
 *   approving);
 * - the driver is reminded 30, 7 and 1 days before, in the app inbox and by
 *   push, once per step;
 * - on the day a required document expires the driver is taken out of
 *   dispatch - offline, open offers withdrawn - and cannot go online again
 *   until a renewed document is approved;
 * - administrators see what expires soon.
 *
 * Dates are calendar days in Kinshasa: a licence valid "until 3 December" is
 * valid all of that day.
 */
final class DocumentExpiry
{
    /** Reminder steps: notice name => days before expiry. */
    public const STEPS = ['days_30' => 30, 'days_7' => 7, 'days_1' => 1];

    public function __construct(
        private readonly PushNotifier $push,
        private readonly AuditLogger $audit,
    ) {}

    /** Document types that expire and are needed to work. */
    public static function requiredExpiring(): array
    {
        return (array) config('dispatch.expiring_documents', ['licence', 'insurance']);
    }

    public static function today(): CarbonImmutable
    {
        return CarbonImmutable::now('Africa/Kinshasa')->startOfDay();
    }

    /**
     * The approved document in force for each type: the newest approved one.
     *
     * @return Collection<string, DriverDocument>
     */
    public function current(Driver $driver): Collection
    {
        return DriverDocument::query()
            ->where('driver_id', $driver->id)
            ->where('status', 'approved')
            ->orderByDesc('reviewed_at')
            ->orderByDesc('id')
            ->get()
            ->unique('type')
            ->keyBy('type');
    }

    /**
     * Required documents that have run out, by type.
     *
     * @return array<int, string>
     */
    public function expiredRequired(Driver $driver): array
    {
        $today = self::today()->toDateString();
        $expired = [];

        foreach ($this->current($driver) as $type => $document) {
            $expiresOn = $document->getAttribute('expires_on');

            if (in_array($type, self::requiredExpiring(), true)
                && $expiresOn !== null
                && self::dateOf($expiresOn) < $today) {
                $expired[] = (string) $type;
            }
        }

        return $expired;
    }

    /**
     * What the driver app shows: each document in force and when it ends.
     *
     * @return array{expired: array<int, string>, documents: array<int, array<string, mixed>>}
     */
    public function summary(Driver $driver): array
    {
        $today = self::today();

        return [
            'expired' => $this->expiredRequired($driver),
            'documents' => $this->current($driver)->map(function (DriverDocument $document) use ($today): array {
                $expiresOn = $document->getAttribute('expires_on');
                $date = $expiresOn === null ? null : CarbonImmutable::parse(self::dateOf($expiresOn), 'Africa/Kinshasa');

                return [
                    'type' => $document->type,
                    'expires_on' => $date?->toDateString(),
                    'days_left' => $date === null ? null : (int) $today->diffInDays($date, false),
                    'renewal_pending' => DriverDocument::query()
                        ->where('driver_id', $document->driver_id)
                        ->where('type', $document->type)
                        ->where('status', 'pending')
                        ->exists(),
                ];
            })->values()->all(),
        ];
    }

    /**
     * The daily pass: reminders, then suspensions. Returns what it did.
     *
     * @return array{reminders: int, suspended: int}
     */
    public function run(): array
    {
        $today = self::today();
        $reminders = 0;
        $suspended = 0;

        $documents = DriverDocument::query()
            ->where('status', 'approved')
            ->whereNotNull('expires_on')
            ->where('expires_on', '<=', $today->addDays(max(self::STEPS))->toDateString())
            ->with('driver.user')
            ->get();

        foreach ($documents as $document) {
            $driver = $document->getRelationValue('driver');

            // Replaced by a newer approved document: nothing to remind about.
            if (! $driver instanceof Driver || $this->current($driver)->get($document->type)?->id !== $document->id) {
                continue;
            }

            $date = CarbonImmutable::parse(self::dateOf($document->getAttribute('expires_on')), 'Africa/Kinshasa');
            $daysLeft = (int) $today->diffInDays($date, false);

            if ($daysLeft < 0) {
                if ($this->once($document, 'expired')) {
                    $this->notifyExpired($driver, $document);
                }

                continue;
            }

            // The nearest step reached, so a document added with 5 days left
            // gets the 7-day reminder once, not the 30-day one too.
            $step = collect(self::STEPS)->filter(fn (int $days): bool => $daysLeft <= $days)->sort()->keys()->first();

            if ($step !== null && $this->once($document, (string) $step)) {
                $this->remind($driver, $document, $daysLeft);
                $reminders++;
            }
        }

        // Suspension is applied to every driver with an expired required
        // document, notified or not, so a missed run cannot leave one working.
        $drivers = Driver::query()
            ->where('availability', 'online')
            ->whereHas('documents', fn ($q) => $q->where('status', 'approved')
                ->whereIn('type', self::requiredExpiring())
                ->where('expires_on', '<', $today->toDateString()))
            ->get();

        foreach ($drivers as $driver) {
            if ($this->expiredRequired($driver) !== []) {
                $this->takeOutOfDispatch($driver);
                $suspended++;
            }
        }

        return ['reminders' => $reminders, 'suspended' => $suspended];
    }

    /**
     * Offline, and no longer asked about anything. Not a KYC suspension: the
     * account is fine, and an approved renewal lets them straight back on.
     */
    public function takeOutOfDispatch(Driver $driver): void
    {
        DB::transaction(function () use ($driver): void {
            $driver->forceFill(['availability' => 'offline', 'idle_since' => null])->save();

            DispatchOffer::query()
                ->where('driver_id', $driver->id)
                ->where('status', 'offered')
                ->update(['status' => 'expired', 'responded_at' => now(), 'updated_at' => now()]);

            $this->audit->record('driver.dispatch_paused_documents_expired', $driver, after: [
                'expired' => $this->expiredRequired($driver),
            ]);
        });
    }

    /** Remember a notice; false if it was already sent. */
    private function once(DriverDocument $document, string $notice): bool
    {
        try {
            DB::transaction(fn () => DB::table('driver_document_notices')->insert([
                'driver_document_id' => $document->id,
                'notice' => $notice,
                'sent_at' => now(),
            ]));

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    /*
     * One whole sentence per document: the inbox renders a translation key
     * with its values, and a document name spliced in as a value would stay
     * in English inside a French sentence.
     */

    private function remind(Driver $driver, DriverDocument $document, int $daysLeft): void
    {
        $body = match ($document->type) {
            'licence' => $daysLeft <= 1
                ? PushNotifier::translatable('Your driving licence expires tomorrow. Upload the renewed one in the app to keep receiving orders.')
                : PushNotifier::translatable('Your driving licence expires in :days days. Upload the renewed one in the app to keep receiving orders.'),
            'insurance' => $daysLeft <= 1
                ? PushNotifier::translatable('Your insurance expires tomorrow. Upload the renewed certificate in the app to keep receiving orders.')
                : PushNotifier::translatable('Your insurance expires in :days days. Upload the renewed certificate in the app to keep receiving orders.'),
            default => $daysLeft <= 1
                ? PushNotifier::translatable('One of your documents expires tomorrow. Upload the renewed one in the app.')
                : PushNotifier::translatable('One of your documents expires in :days days. Upload the renewed one in the app.'),
        };

        $this->push->notify((int) $driver->user_id, 'driver', [
            PushNotifier::translatable('A document expires soon'),
            $body,
        ], [
            'days' => (string) $daysLeft,
        ], ['type' => 'driver.document_expiring', 'document_type' => $document->type]);
    }

    private function notifyExpired(Driver $driver, DriverDocument $document): void
    {
        $body = match ($document->type) {
            'licence' => PushNotifier::translatable('Your driving licence has expired. You will not receive orders until the renewed one is approved.'),
            'insurance' => PushNotifier::translatable('Your insurance has expired. You will not receive orders until the renewed certificate is approved.'),
            default => PushNotifier::translatable('One of your documents has expired. Upload the renewed one in the app.'),
        };

        $this->push->notify((int) $driver->user_id, 'driver', [
            PushNotifier::translatable('A document has expired'),
            $body,
        ], [], ['type' => 'driver.document_expired', 'document_type' => $document->type]);
    }

    private static function dateOf(mixed $value): string
    {
        return $value instanceof \DateTimeInterface ? $value->format('Y-m-d') : substr((string) $value, 0, 10);
    }
}
