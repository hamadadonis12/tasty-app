<?php

declare(strict_types=1);

namespace App\Support\Security;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Proof that a customer just typed a code sent to their own phone
 * (enterprise gaps B4, "step up").
 *
 * When a risk rule asks for it, checkout is refused with STEP_UP_REQUIRED.
 * The app asks for a code (POST customer/step-up/request), the customer types
 * it (POST customer/step-up/verify) and gets a pass, which the app sends with
 * the retried order (X-Step-Up-Token). A pass belongs to one account, lasts
 * ten minutes and is good for one order.
 *
 * Kept here rather than in a module because two use it: Identity issues it
 * after checking the code, Risk accepts it at checkout. Only a hash of the
 * pass is stored.
 */
final class StepUpPasses
{
    public const MINUTES = 10;

    public static function issue(int $userId): string
    {
        $pass = Str::random(40);

        Cache::put(self::key($userId, $pass), true, now()->addMinutes(self::MINUTES));

        return $pass;
    }

    /** Whether the pass is good for this account. A good pass is used up. */
    public static function consume(int $userId, ?string $pass): bool
    {
        if ($pass === null || $pass === '') {
            return false;
        }

        return Cache::pull(self::key($userId, $pass)) === true;
    }

    private static function key(int $userId, string $pass): string
    {
        return 'step-up:'.hash('sha256', $userId.'|'.$pass);
    }
}
