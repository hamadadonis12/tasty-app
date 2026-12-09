<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;

/**
 * The query builder for sign-in tokens. Bulk deletes and updates -
 * `$user->tokens()->delete()`, which signing out everywhere, suspension and
 * password changes use - fire no model events, so they forget the cached
 * tokens they touch here (audit G-90).
 *
 * @template TModel of PersonalAccessToken
 *
 * @extends Builder<TModel>
 */
final class TokenQuery extends Builder
{
    public function delete()
    {
        $ids = $this->affectedIds();
        $result = parent::delete();
        PersonalAccessToken::forget($ids);

        return $result;
    }

    public function update(array $values)
    {
        // The once-a-minute "last used" stamp changes nothing a request
        // checks, so the cached copy stays.
        if (array_diff(array_keys($values), ['last_used_at', 'updated_at']) === []) {
            return parent::update($values);
        }

        $ids = $this->affectedIds();
        $result = parent::update($values);
        PersonalAccessToken::forget($ids);

        return $result;
    }

    /** @return list<int> */
    private function affectedIds(): array
    {
        return array_values(array_map('intval', (clone $this)->pluck($this->getModel()->getQualifiedKeyName())->all()));
    }
}
