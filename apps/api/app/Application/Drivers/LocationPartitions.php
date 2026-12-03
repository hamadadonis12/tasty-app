<?php

declare(strict_types=1);

namespace App\Application\Drivers;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Keeping position history's daily partitions in step with the calendar.
 *
 * Creates the days ahead so a report never has to wait for one, and drops the
 * days past retention whole - the reason the table is partitioned at all.
 */
final class LocationPartitions
{
    public const RETENTION_DAYS = 30;

    /** @return array{created: array<int, string>, dropped: array<int, string>, purged: int} */
    public function maintain(?Carbon $today = null): array
    {
        $today = ($today ?? Carbon::now('UTC'))->copy()->setTimezone('UTC')->startOfDay();

        $created = [];
        for ($offset = 0; $offset <= 3; $offset++) {
            $day = $today->copy()->addDays($offset);
            $name = $this->name($day);

            if (! $this->exists($name)) {
                DB::statement(sprintf(
                    "create table \"%s\" partition of driver_location_history for values from ('%s 00:00:00+00') to ('%s 00:00:00+00')",
                    $name, $day->toDateString(), $day->copy()->addDay()->toDateString(),
                ));
                $created[] = $name;
            }
        }

        $cutoff = $today->copy()->subDays(self::RETENTION_DAYS)->format('Ymd');
        $dropped = [];

        foreach ($this->partitions() as $name) {
            $date = substr($name, -8);

            if (ctype_digit($date) && $date < $cutoff) {
                DB::statement("drop table \"{$name}\"");
                $dropped[] = $name;
            }
        }

        /*
         * The catch-all partition holds fixes dated outside every day's
         * partition. It is never dropped, so its old rows are deleted here
         * (audit NF-045): otherwise they escaped the 30-day limit for good.
         */
        // By when the server received it as well (audit NF-058): a fix dated
        // far in the future would otherwise never get old enough to go.
        $cutoffAt = $today->copy()->subDays(self::RETENTION_DAYS)->toDateTimeString();
        $purged = DB::delete(
            'delete from driver_location_history_default where recorded_at < ? or created_at < ?',
            [$cutoffAt, $cutoffAt],
        );

        return ['created' => $created, 'dropped' => $dropped, 'purged' => $purged];
    }

    private function name(Carbon $day): string
    {
        return 'driver_location_history_'.$day->format('Ymd');
    }

    private function exists(string $name): bool
    {
        return in_array($name, $this->partitions(), true);
    }

    /** @return array<int, string> */
    private function partitions(): array
    {
        return array_map(fn ($row): string => $row->name, DB::select("
            select c.relname as name
              from pg_inherits i
              join pg_class c on c.oid = i.inhrelid
              join pg_class p on p.oid = i.inhparent
             where p.relname = 'driver_location_history'
        "));
    }
}
