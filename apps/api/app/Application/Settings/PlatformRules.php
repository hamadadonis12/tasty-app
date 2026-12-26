<?php

declare(strict_types=1);

namespace App\Application\Settings;

use App\Models\User;

/**
 * The rules every portal follows that administrators may change in the
 * console (cities, team and settings page, portal redesign): the refund an
 * administrator may give without a second one, and how long an order may
 * wait for a driver before it is cancelled and refunded. The server's
 * configuration gives the defaults; a saved value is laid over them, and
 * every change is audited (PlatformSettings).
 */
final class PlatformRules
{
    public const KEY = 'rules';

    public function __construct(private readonly PlatformSettings $settings) {}

    /** @return array{refund_limit_minor: array<string, int>, no_driver_cancel_minutes: int} */
    public function all(): array
    {
        $rules = $this->settings->get(self::KEY, self::defaults());

        return [
            'refund_limit_minor' => array_map('intval', (array) $rules['refund_limit_minor']),
            'no_driver_cancel_minutes' => (int) $rules['no_driver_cancel_minutes'],
        ];
    }

    public function refundLimit(string $currency): int
    {
        return (int) ($this->all()['refund_limit_minor'][$currency] ?? 0);
    }

    public function noDriverCancelMinutes(): int
    {
        return $this->all()['no_driver_cancel_minutes'];
    }

    /**
     * @param  array{refund_limit_minor?: array<string, int>, no_driver_cancel_minutes?: int}  $changes
     * @return array{refund_limit_minor: array<string, int>, no_driver_cancel_minutes: int}
     */
    public function change(array $changes, User $actor): array
    {
        $this->settings->put(self::KEY, self::defaults(), $changes, $actor);

        return $this->all();
    }

    /** @return array{refund_limit_minor: array<string, int>, no_driver_cancel_minutes: int} */
    private static function defaults(): array
    {
        return [
            'refund_limit_minor' => array_map('intval', (array) config('support.chat.refund_limit_minor', [])),
            'no_driver_cancel_minutes' => (int) config('dispatch.starved_cancel_after_minutes', 45),
        ];
    }
}
