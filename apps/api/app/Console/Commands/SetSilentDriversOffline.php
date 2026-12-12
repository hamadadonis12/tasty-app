<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Drivers\OnlineSessions;
use App\Domain\Deliveries\DeliveryStage;
use App\Models\Driver;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Drivers whose app went quiet are set offline (audit NF-044).
 *
 * A driver whose app was killed stayed "online" forever: dispatch skipped
 * them, but the live map and online counts did not. A driver on a delivery is
 * left alone - their phone may just be in a dead spot, and operations follow
 * that delivery separately.
 */
final class SetSilentDriversOffline extends Command
{
    protected $signature = 'drivers:offline-when-silent';

    protected $description = 'Set drivers offline when their app has sent no position for a while and they carry nothing';

    public function handle(OnlineSessions $sessions): int
    {
        $cutoff = now()->subMinutes((int) config('dispatch.offline_after_silent_minutes', 10));

        $count = Driver::query()
            ->where('availability', 'online')
            ->where(fn ($q) => $q
                ->whereNull('current_location_id')
                ->orWhereNotExists(fn ($l) => $l->select(DB::raw(1))
                    ->from('driver_locations')
                    ->whereColumn('driver_locations.id', 'drivers.current_location_id')
                    ->where('driver_locations.recorded_at', '>', $cutoff)))
            ->where(fn ($q) => $q->whereNull('last_online_at')->orWhere('last_online_at', '<', $cutoff))
            ->whereDoesntHave('deliveries', fn ($d) => $d->whereNotIn('stage', [
                DeliveryStage::Delivered->value,
                DeliveryStage::Cancelled->value,
                DeliveryStage::Reassigned->value,
            ]))
            ->update(['availability' => 'offline', 'idle_since' => null]);

        if ($count > 0) {
            $this->info("{$count} silent driver(s) set offline.");
        }

        // Their online time stops at their last position, not now (B2). The
        // same pass closes the time of drivers who went offline another way
        // (signed out on their last phone, for instance).
        $sessions->closeOrphans();

        return self::SUCCESS;
    }
}
