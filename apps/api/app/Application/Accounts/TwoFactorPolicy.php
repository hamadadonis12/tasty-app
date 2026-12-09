<?php

declare(strict_types=1);

namespace App\Application\Accounts;

use App\Domain\Accounts\Role;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Whether an administrator must have two-step sign-in on, and from when
 * (audit G-69).
 *
 * TWO_FACTOR_REQUIRED_FOR_ADMINS turns the rule on. TWO_FACTOR_ADMIN_GRACE_DAYS
 * gives administrators that many days to turn it on, counted from
 * TWO_FACTOR_ENFORCED_FROM (the day the rule was switched on) or from the
 * account's creation, whichever is later - so switching the rule on does not
 * lock out every existing administrator at once, and a new administrator
 * gets the same time to set up a phone. During the grace period the console
 * works and shows how long is left; after it, only the setup page opens.
 * With no grace (the default) the rule applies immediately.
 */
final class TwoFactorPolicy
{
    /** Whether the rule applies to this account at all. */
    public function appliesTo(User $user): bool
    {
        return (bool) config('auth.two_factor.required_for_admins')
            && $user->hasRole(Role::TastyLifeAdmin->value);
    }

    /**
     * The end of this account's grace period, while it still has one: null
     * when the rule does not apply, two-step is already on, or the grace has
     * run out.
     */
    public function graceEndsAt(User $user): ?CarbonImmutable
    {
        if (! $this->appliesTo($user) || $user->hasTwoFactor()) {
            return null;
        }

        $days = max(0, (int) config('auth.two_factor.admin_grace_days', 0));

        if ($days === 0) {
            return null;
        }

        $start = CarbonImmutable::parse($user->getAttribute('created_at') ?? 'now');
        $enforcedFrom = (string) config('auth.two_factor.enforced_from', '');

        if ($enforcedFrom !== '') {
            $start = $start->max(CarbonImmutable::parse($enforcedFrom));
        }

        $ends = $start->addDays($days);

        return $ends->isFuture() ? $ends : null;
    }

    /** The console is closed to this account until it turns two-step on. */
    public function blocks(User $user): bool
    {
        return $this->appliesTo($user)
            && ! $user->hasTwoFactor()
            && $this->graceEndsAt($user) === null;
    }
}
