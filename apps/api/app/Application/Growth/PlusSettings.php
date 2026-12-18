<?php

declare(strict_types=1);

namespace App\Application\Growth;

use App\Application\Settings\PlatformSettings;
use App\Models\User;

/**
 * The switches of TastyLife Plus an administrator changes on the console's
 * Plus page: whether members can pay for it yet, when they are reminded
 * and how long a renewal may wait. Laid over config/plus.php; each save is
 * audited (PlatformSettings).
 */
final class PlusSettings
{
    public const KEY = 'plus';

    public function __construct(private readonly PlatformSettings $settings) {}

    /** @return array{payments_enabled: bool, reminder_days: int, renewal_grace_days: int, payment_wait_minutes: int, trial_days: int} */
    public function all(): array
    {
        $raw = $this->settings->get(self::KEY, (array) config('plus'));

        return [
            'payments_enabled' => (bool) ($raw['payments_enabled'] ?? false),
            'reminder_days' => max(0, (int) ($raw['reminder_days'] ?? 3)),
            'renewal_grace_days' => max(0, (int) ($raw['renewal_grace_days'] ?? 3)),
            'payment_wait_minutes' => max(5, (int) ($raw['payment_wait_minutes'] ?? 30)),
            'trial_days' => min(60, max(0, (int) ($raw['trial_days'] ?? 0))),
        ];
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array{payments_enabled: bool, reminder_days: int, renewal_grace_days: int, payment_wait_minutes: int, trial_days: int}
     */
    public function save(array $changes, User $actor): array
    {
        $this->settings->put(self::KEY, (array) config('plus'), $changes, $actor);

        return $this->all();
    }
}
