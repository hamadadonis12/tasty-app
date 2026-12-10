<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken as SanctumToken;
use Throwable;

/**
 * A sign-in token, looked up from the cache instead of the database on most
 * requests (audit G-90).
 *
 * Every authenticated request used to read personal_access_tokens and then
 * write last_used_at back: one read and one write per request, the heaviest
 * table traffic the API had. Now:
 *
 * - the token row is cached for a short time (60 s by default,
 *   SANCTUM_TOKEN_CACHE_SECONDS); the secret is still checked against the
 *   stored hash on every request;
 * - last_used_at is written at most once a minute per token.
 *
 * Revoked means revoked at once. Every way a token is removed or changed -
 * signing out, an admin revoking sessions, a suspension, a password change,
 * deleting the account - goes through this model or its query builder (see
 * TokenQuery), which forgets the cached copy immediately and again after the
 * transaction commits, so a request in between cannot put the old row back.
 * The account itself (suspended or not) is still read from the database on
 * every request.
 */
final class PersonalAccessToken extends SanctumToken
{
    use HasFactory;

    /** last_used_at is not written more often than this. */
    private const LAST_USED_RESOLUTION_SECONDS = 60;

    protected $table = 'personal_access_tokens';

    protected static function booted(): void
    {
        self::deleted(fn (self $token) => self::forget([(int) $token->getKey()]));

        // Any real change (abilities, expiry) is forgotten too. The
        // once-a-minute last_used_at write is not: the cached copy is only
        // stale on a field nothing reads from it.
        self::updated(function (self $token): void {
            if (array_diff(array_keys($token->getChanges()), ['last_used_at', 'updated_at']) !== []) {
                self::forget([(int) $token->getKey()]);
            }
        });
    }

    /**
     * @param  string  $token  "<id>|<secret>", as issued
     */
    public static function findToken($token)
    {
        if (! str_contains((string) $token, '|')) {
            return parent::findToken($token);
        }

        [$id, $secret] = explode('|', (string) $token, 2);

        if (! ctype_digit($id)) {
            return null;
        }

        $instance = self::cached((int) $id);

        return $instance !== null && hash_equals((string) $instance->getAttribute('token'), hash('sha256', $secret))
            ? $instance
            : null;
    }

    /**
     * Skips the write when only last_used_at changed and it was written less
     * than a minute ago.
     *
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        if ($this->exists && array_keys($this->getDirty()) === ['last_used_at'] && ! $this->lastUsedIsDue()) {
            $this->syncOriginal();

            return true;
        }

        return parent::save($options);
    }

    /**
     * Whether this token's last_used_at should be written now: once per
     * minute, claimed in the cache so concurrent requests agree. Kept apart
     * from the cached row, which is never written back (a write-back racing
     * a sign-out could restore a revoked token).
     */
    private function lastUsedIsDue(): bool
    {
        try {
            return Cache::add(self::key((int) $this->getKey()).':used', 1, self::LAST_USED_RESOLUTION_SECONDS);
        } catch (Throwable) {
            return true;
        }
    }

    /**
     * @param  \Illuminate\Database\Query\Builder  $query
     * @return TokenQuery<self>
     */
    public function newEloquentBuilder($query): Builder
    {
        return new TokenQuery($query);
    }

    /**
     * Forgets cached tokens, now and again once the surrounding transaction
     * (if any) has committed.
     *
     * @param  list<int>  $ids
     */
    public static function forget(array $ids): void
    {
        if ($ids === []) {
            return;
        }

        $drop = function () use ($ids): void {
            try {
                Cache::deleteMultiple(array_map(self::key(...), $ids));
            } catch (Throwable $e) {
                // A cache that cannot be written cannot serve stale tokens
                // either once its entries expire; say so loudly meanwhile.
                Log::error('Signed-out tokens could not be removed from the cache.', ['error' => $e->getMessage()]);
            }
        };

        $drop();
        DB::afterCommit($drop);
    }

    private static function cached(int $id): ?self
    {
        $seconds = (int) config('sanctum.token_cache_seconds', 60);

        if ($seconds <= 0) {
            return self::query()->find($id);
        }

        try {
            $attributes = Cache::remember(self::key($id), $seconds, function () use ($id): array|false {
                $row = self::query()->find($id);

                // A miss is cached too (as false), briefly, so guessing ids
                // does not reach the database each time.
                return $row === null ? false : $row->getAttributes();
            });
        } catch (Throwable) {
            return self::query()->find($id);
        }

        if (! is_array($attributes)) {
            return null;
        }

        /** @var self $token */
        $token = (new self)->newFromBuilder($attributes);

        return $token;
    }

    private static function key(int $id): string
    {
        return "sanctum:token:{$id}";
    }
}
