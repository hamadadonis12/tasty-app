<?php

declare(strict_types=1);

namespace App\Application\Privacy;

use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Consent;
use App\Models\User;
use Illuminate\Contracts\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * What each person agreed to, and when (close-out A6; DRC Digital Code,
 * law 23-010, which asks for free, specific and informed consent, and proof
 * of it).
 *
 * - Purposes: marketing by push, SMS or email; analytics; location in the
 *   background; personalised ads. Each is asked for and answered on its own.
 * - Nothing is assumed: with no answer on record the answer is no.
 * - Every change is a new row with the wording version, where it was given
 *   (app settings, the first-launch question, the question after a first
 *   order, the portal) and when. The history is the proof; it goes with the
 *   data export, and is erased with the account.
 * - Withdrawing is as easy as giving: the same switch, at any time.
 *
 * Other modules ask allows() before using a person's data for a purpose, or
 * filter a list of people with whereAllowed(). The marketing worker's
 * campaign audience must do so for every send (docs/compliance/
 * drc-data-protection.md, "Campaigns").
 */
final class Consents
{
    public const PURPOSES = [
        'marketing_push',
        'marketing_sms',
        'marketing_email',
        'analytics',
        'location_background',
        'personalised_ads',
    ];

    /** The purposes each kind of account is asked about. */
    public const BY_SUBJECT = [
        'customer' => ['analytics', 'marketing_push', 'marketing_sms', 'marketing_email', 'personalised_ads'],
        'driver' => ['analytics', 'location_background', 'marketing_push', 'marketing_sms'],
        'owner' => ['analytics', 'marketing_email', 'marketing_sms'],
    ];

    /**
     * The wording now shown for each purpose. When the lawyer changes a text
     * materially, raise its version: people who agreed to an older one are
     * shown `needs_review` and asked again; until they answer, their earlier
     * answer stands.
     */
    public const VERSIONS = [
        'marketing_push' => '2026-12',
        'marketing_sms' => '2026-12',
        'marketing_email' => '2026-12',
        'analytics' => '2026-12',
        'location_background' => '2026-12',
        'personalised_ads' => '2026-12',
    ];

    /** Where a consent was given or withdrawn. */
    public const SOURCES = [
        'settings',            // the privacy settings screen
        'first_launch',        // the question on the app's first launch
        'after_first_order',   // the marketing question after a first order
        'portal',              // the restaurant portal
        'support',             // recorded by support at the person's request
    ];

    /**
     * Does this person agree to this purpose now? False with no answer on
     * record. The check for one person before acting on their data.
     */
    public static function allows(User|int $subject, string $purpose): bool
    {
        self::mustBePurpose($purpose);

        return Consent::query()->allowing($purpose)
            ->where('user_id', $subject instanceof User ? $subject->id : $subject)
            ->exists();
    }

    /**
     * Keep only the people who agree to this purpose now, in any query that
     * has a login id column: `Consents::whereAllowed($customers, 'marketing_push',
     * 'customers.user_id')`. The filter for lists (campaign audiences).
     *
     * @template TQuery of QueryBuilder|EloquentBuilder<\Illuminate\Database\Eloquent\Model>
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function whereAllowed(QueryBuilder|EloquentBuilder $query, string $purpose, string $userIdColumn = 'user_id'): QueryBuilder|EloquentBuilder
    {
        self::mustBePurpose($purpose);

        return $query->whereIn($userIdColumn, Consent::query()->allowing($purpose)->select('user_id'));
    }

    /**
     * Of these logins, the ones that agree to the purpose now.
     *
     * @param  list<int>  $userIds
     * @return list<int>
     */
    public static function filter(array $userIds, string $purpose): array
    {
        self::mustBePurpose($purpose);

        if ($userIds === []) {
            return [];
        }

        return Consent::query()->allowing($purpose)->whereIn('user_id', $userIds)
            ->pluck('user_id')->map(fn ($id): int => (int) $id)->values()->all();
    }

    /**
     * Record answers. Only real changes are written: the same answer again,
     * on the same wording, adds no row.
     *
     * @param  array<string, bool>  $answers  purpose => given
     */
    public function record(User $user, string $subject, array $answers, string $source, ?string $ip = null): void
    {
        if (! array_key_exists($subject, self::BY_SUBJECT)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['subject' => [__('Unknown kind of account.')]]);
        }
        if (! in_array($source, self::SOURCES, true)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['source' => [__('Unknown place the answer was given.')]]);
        }
        foreach (array_keys($answers) as $purpose) {
            if (! in_array($purpose, self::BY_SUBJECT[$subject], true)) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['purpose' => [__('This choice does not apply to your account.')]]);
            }
        }

        foreach ($answers as $purpose => $given) {
            $this->write($user, $subject, $purpose, (bool) $given, $source, $ip);
        }
    }

    /**
     * Each purpose the account is asked about, with its current answer.
     *
     * @return list<array<string, mixed>>
     */
    public function current(User $user, string $subject): array
    {
        $rows = Consent::query()->where('user_id', $user->id)->where('is_current', true)->get()->keyBy('purpose');

        return array_map(function (string $purpose) use ($rows): array {
            $row = $rows->get($purpose);

            return [
                'purpose' => $purpose,
                'given' => (bool) $row?->given,
                // False until the person has answered once: the app asks then.
                'answered' => $row !== null,
                'version' => $row?->version,
                'current_version' => self::VERSIONS[$purpose],
                // Agreed to an older wording: ask again.
                'needs_review' => $row !== null && $row->given && $row->version !== self::VERSIONS[$purpose],
                'source' => $row?->source,
                'changed_at' => $row?->created_at?->toIso8601String(),
            ];
        }, self::BY_SUBJECT[$subject]);
    }

    /**
     * Every answer this person ever gave, oldest first: part of their data
     * export.
     *
     * @return list<array<string, mixed>>
     */
    public function history(User $user): array
    {
        return Consent::query()->where('user_id', $user->id)->orderBy('id')->get()
            ->map(fn (Consent $c): array => [
                'purpose' => $c->purpose,
                'given' => $c->given,
                'version' => $c->version,
                'source' => $c->source,
                'as' => $c->subject,
                'at' => $c->created_at?->toIso8601String(),
            ])->values()->all();
    }

    /** With the account: every row about this person. */
    public function erase(User|int $user): int
    {
        return Consent::query()->where('user_id', $user instanceof User ? $user->id : $user)->delete();
    }

    /**
     * Daily: records of accounts marked deleted, however they were deleted
     * (the customer's own deletion erases them at once; this catches any
     * other path, today or later).
     */
    public function sweepDeleted(): int
    {
        return Consent::query()
            ->whereIn('user_id', User::query()->whereNotNull('account_deleted_at')->select('id'))
            ->delete();
    }

    private function write(User $user, string $subject, string $purpose, bool $given, string $source, ?string $ip): void
    {
        $version = self::VERSIONS[$purpose];

        try {
            DB::transaction(function () use ($user, $subject, $purpose, $given, $source, $ip, $version): void {
                $current = Consent::query()->where('user_id', $user->id)->where('purpose', $purpose)
                    ->where('is_current', true)->lockForUpdate()->first();

                if ($current !== null && $current->given === $given && $current->version === $version) {
                    return;
                }

                $current?->forceFill(['is_current' => false])->save();

                Consent::create([
                    'user_id' => $user->id,
                    'subject' => $subject,
                    'purpose' => $purpose,
                    'version' => $version,
                    'given' => $given,
                    'given_at' => $given ? now() : null,
                    'withdrawn_at' => $given ? null : now(),
                    'source' => $source,
                    'is_current' => true,
                    'ip_address' => $ip,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // Two taps at once: the other one was written, and is the answer.
        }
    }

    private static function mustBePurpose(string $purpose): void
    {
        if (! in_array($purpose, self::PURPOSES, true)) {
            throw new \InvalidArgumentException("Unknown consent purpose: {$purpose}");
        }
    }
}
