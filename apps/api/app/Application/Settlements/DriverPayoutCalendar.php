<?php

declare(strict_types=1);

namespace App\Application\Settlements;

use App\Application\Cities\CityDirectory;
use App\Domain\Deliveries\DriverPayouts;
use App\Models\SettlementStatement;
use Carbon\CarbonImmutable;

/**
 * The driver's next payout (enterprise gaps B2), from the settlement
 * calendar (config/settlements.php) that also runs settlements:generate.
 *
 * Statements are made once a week for the week before; an administrator
 * then pays and marks them paid. So "next payout" is honest about what the
 * system knows: the date of the next statement and the week it covers, how
 * many days the payment usually follows when operations have said so, and
 * any earlier statement that is still waiting to be paid.
 */
final class DriverPayoutCalendar implements DriverPayouts
{
    public function __construct(private readonly CityDirectory $cities) {}

    public function nextFor(int $driverId, ?int $cityId, ?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $next = self::nextStatementAt($now);

        // The week it covers, Monday to Monday in the driver's city's time.
        $tz = $this->cities->timezone($cityId);
        $coversTo = $next->setTimezone($tz)->startOfWeek(CarbonImmutable::MONDAY);
        $coversFrom = $coversTo->subWeek();

        $waiting = SettlementStatement::query()
            ->where('party_type', 'driver')
            ->where('driver_id', $driverId)
            ->where('status', 'issued')
            ->where('net_minor', '>', 0)
            ->orderByDesc('period_end')
            ->first();

        $within = config('settlements.driver_paid_within_days');

        return [
            'schedule' => 'weekly',
            'next_statement_at' => $next->toIso8601String(),
            'covers_from' => $coversFrom->toIso8601String(),
            'covers_to' => $coversTo->toIso8601String(),
            'paid_within_days' => $within === null ? null : max(0, (int) $within),
            'waiting' => $waiting === null ? null : [
                'number' => (string) $waiting->getAttribute('number'),
                'net_minor' => (int) $waiting->getAttribute('net_minor'),
                'currency' => (string) $waiting->getAttribute('currency'),
                'period_end' => $waiting->getAttribute('period_end')?->toIso8601String() ?? '',
            ],
        ];
    }

    /** The next time settlements:generate runs, after $now. */
    public static function nextStatementAt(CarbonImmutable $now): CarbonImmutable
    {
        $tz = (string) config('settlements.timezone', 'Africa/Kinshasa');
        $weekday = (int) config('settlements.weekday', 1);
        $weekday = $weekday >= 1 && $weekday <= 7 ? $weekday : 1;
        [$hour, $minute] = array_map('intval', explode(':', (string) config('settlements.time', '03:00')) + [1 => '0']);

        $local = $now->setTimezone($tz);
        $candidate = $local->setTime($hour, $minute)->addDays(($weekday - $local->isoWeekday() + 7) % 7);

        if ($candidate->lte($local)) {
            $candidate = $candidate->addWeek();
        }

        return $candidate->utc();
    }
}
