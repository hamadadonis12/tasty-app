<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Support\Security\BlindIndex;
use Illuminate\Database\Eloquent\Builder;

/**
 * A model whose `phone` is stored encrypted, with `phone_hash` beside it for
 * lookups (tracker G-71). The cast is declared in the model's casts();
 * this keeps the fingerprint in step and gives the one way to search.
 *
 * Always look a number up with wherePhone(), never where('phone', ...): the
 * column holds ciphertext, so a plain comparison never matches.
 */
trait HasEncryptedPhone
{
    protected static function bootHasEncryptedPhone(): void
    {
        static::saving(function (self $model): void {
            if ($model->isDirty('phone') || ($model->getAttributes()['phone_hash'] ?? null) === null) {
                $model->setAttribute('phone_hash', BlindIndex::phone($model->getAttribute('phone')));
            }
        });
    }

    /**
     * Rows for this number. A row written before the column was encrypted,
     * and not yet swept up by `privacy:encrypt-contacts`, has no fingerprint
     * and a plain number: it is matched too, so nobody is locked out and no
     * second account is opened for the same number in between.
     *
     * @param  Builder<static>  $query
     * @param  list<string>|string  $phones  in E.164
     * @return Builder<static>
     */
    public function scopeWherePhone(Builder $query, array|string $phones): Builder
    {
        $phones = array_values(array_filter((array) $phones, fn (string $p): bool => $p !== ''));
        $hashes = array_merge(...array_map(fn (string $p): array => BlindIndex::phoneCandidates($p), $phones ?: ['']));
        $column = $query->qualifyColumn('phone');
        $hashColumn = $query->qualifyColumn('phone_hash');

        if ($phones === [] || $hashes === []) {
            return $query->whereRaw('false');
        }

        return $query->where(fn (Builder $q) => $q
            ->whereIn($hashColumn, $hashes)
            ->orWhere(fn (Builder $legacy) => $legacy->whereNull($hashColumn)->whereIn($column, $phones)));
    }
}
