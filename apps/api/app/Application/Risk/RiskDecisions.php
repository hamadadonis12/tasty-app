<?php

declare(strict_types=1);

namespace App\Application\Risk;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Every automatic decision other than a plain pass, written down
 * (enterprise gaps B4): a rule that only watches ("allow"), asked for a code
 * ("step_up", with "passed" once the code was given), held an order, or
 * blocked. Rows are never changed afterwards; the risk page lists them.
 *
 * Written outside any order transaction (the checks run before checkout
 * starts its own), so a refused checkout still leaves its record.
 */
final class RiskDecisions
{
    public const ACTIONS = ['allow', 'step_up', 'hold', 'block'];

    /** @param  array<string, mixed>  $details */
    public function record(string $checkpoint, string $rule, string $action, array $details = [], ?int $userId = null, ?int $orderId = null, ?string $outcome = null): void
    {
        DB::table('risk_decisions')->insert([
            'public_id' => (string) Str::uuid(),
            'checkpoint' => $checkpoint,
            'rule' => $rule,
            'action' => $action,
            'outcome' => $outcome,
            'details' => $details === [] ? null : json_encode($details, JSON_THROW_ON_ERROR),
            'user_id' => $userId,
            'order_id' => $orderId,
            'created_at' => now(),
        ]);
    }

    /** The strongest of several actions: block, then hold, then step_up, then allow. */
    public static function strongest(string ...$actions): string
    {
        $rank = array_flip(self::ACTIONS);
        $best = 'allow';

        foreach ($actions as $action) {
            if (($rank[$action] ?? 0) > $rank[$best]) {
                $best = $action;
            }
        }

        return $best;
    }
}
