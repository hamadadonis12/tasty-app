<?php

declare(strict_types=1);

namespace App\Application\Risk;

use App\Application\Audit\AuditLogger;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\User;
use App\Support\Security\BlindIndex;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Phones and phone numbers an administrator blocked (enterprise gaps B4).
 *
 * A blocked phone (its install id) or number cannot ask for a sign-in code,
 * sign up, sign in or check out until the block is lifted or runs out. Set
 * from a flag on the risk page; every block and lift is in the audit trail.
 * Numbers and install ids are stored as keyed fingerprints; the page shows
 * "••••4567" or the first characters of the install id.
 */
final class RiskBlocks
{
    public const TYPES = ['device', 'phone'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * The live block that covers this phone or number, if any.
     *
     * @param  list<string>  $phoneHashes
     * @return array{type: string, label: string}|null
     */
    public function find(?string $installId, array $phoneHashes): ?array
    {
        $device = $installId === null ? [] : BlindIndex::candidates('install', $installId);

        if ($device === [] && $phoneHashes === []) {
            return null;
        }

        $row = DB::table('risk_blocks')
            ->whereNull('lifted_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where(function ($q) use ($device, $phoneHashes): void {
                $q->where(fn ($d) => $d->where('subject_type', 'device')->whereIn('subject_hash', $device ?: ['-']))
                    ->orWhere(fn ($p) => $p->where('subject_type', 'phone')->whereIn('subject_hash', $phoneHashes ?: ['-']));
            })
            ->first(['subject_type', 'label']);

        return $row === null ? null : ['type' => (string) $row->subject_type, 'label' => (string) $row->label];
    }

    /**
     * Block a phone (install id) or a phone number (E.164).
     *
     * @return array<string, mixed> the block as the console shows it
     */
    public function block(string $type, string $value, string $reason, User $actor, ?int $flagId = null, ?\DateTimeInterface $expiresAt = null): array
    {
        [$hash, $label] = match ($type) {
            'device' => [BlindIndex::of('install', $value), RiskContext::deviceLabel($value)],
            'phone' => [BlindIndex::phone($value), '••••'.substr($value, -4)],
            default => throw DomainException::of(ErrorCode::ValidationFailed, ['type' => [__('Choose a phone or a number to block.')]]),
        };

        if ($hash === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['value' => [__('This number cannot be blocked.')]]);
        }

        $publicId = (string) Str::uuid();

        try {
            DB::transaction(function () use ($type, $hash, $label, $reason, $actor, $flagId, $expiresAt, $publicId): void {
                DB::table('risk_blocks')->insert([
                    'public_id' => $publicId,
                    'subject_type' => $type,
                    'subject_hash' => $hash,
                    'label' => $label,
                    'reason' => $reason,
                    'risk_flag_id' => $flagId,
                    'created_by' => $actor->id,
                    'expires_at' => $expiresAt,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $this->audit->record('risk.block.created', null, $actor, $reason, after: [
                    'block' => $publicId, 'type' => $type, 'label' => $label,
                    'expires_at' => $expiresAt?->format(DATE_ATOM),
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            throw DomainException::of(ErrorCode::InvalidStageTransition, ['hint' => 'already_blocked'], __('This is already blocked.'));
        }

        return $this->present((array) DB::table('risk_blocks')->where('public_id', $publicId)->first());
    }

    /** @return array<string, mixed> */
    public function lift(string $publicId, User $actor, ?string $note): array
    {
        return DB::transaction(function () use ($publicId, $actor, $note): array {
            $row = DB::table('risk_blocks')->where('public_id', $publicId)->lockForUpdate()->first();

            if ($row === null) {
                throw DomainException::of(ErrorCode::NotFound);
            }

            if ($row->lifted_at !== null) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, ['hint' => 'already_lifted'], __('This block was already lifted.'));
            }

            DB::table('risk_blocks')->where('id', $row->id)->update(['lifted_at' => now(), 'lifted_by' => $actor->id, 'updated_at' => now()]);
            $this->audit->record('risk.block.lifted', null, $actor, $note, before: ['block' => $publicId, 'type' => $row->subject_type, 'label' => $row->label]);

            return $this->present((array) DB::table('risk_blocks')->where('id', $row->id)->first());
        });
    }

    /**
     * Live blocks first, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function list(bool $liveOnly, int $limit = 100): array
    {
        return DB::table('risk_blocks')
            ->when($liveOnly, fn ($q) => $q->whereNull('lifted_at')->where(fn ($e) => $e->whereNull('expires_at')->orWhere('expires_at', '>', now())))
            ->orderByRaw('lifted_at is null desc')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn ($row): array => $this->present((array) $row))
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function present(array $row): array
    {
        $at = fn (string $key): ?string => isset($row[$key]) ? Carbon::parse((string) $row[$key])->toIso8601String() : null;
        $expires = $at('expires_at');

        return [
            'id' => (string) $row['public_id'],
            'type' => (string) $row['subject_type'],
            'label' => (string) $row['label'],
            'reason' => (string) $row['reason'],
            'created_at' => $at('created_at'),
            'expires_at' => $expires,
            'lifted_at' => $at('lifted_at'),
            'live' => $row['lifted_at'] === null && ($expires === null || now()->lt($expires)),
        ];
    }
}
