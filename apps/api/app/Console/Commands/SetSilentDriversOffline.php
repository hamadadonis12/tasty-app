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
 * that delivery separately - for up to an hour; after that they are set
 * offline as well (staging report R1).
 */
final class SetSilentDriversOffline extends Command
{
    protected $signature = 'drivers:offline-when-silent';

    protected $description = 'Set drivers offline when their app has sent no position for a while and they carry nothing';

    public function handle(OnlineSessions $sessions): int
    {
        $cutoff = now()->subMinutes((int) config('dispatch.offline_after_silent_minutes', 10));
        $longCutoff = now()->subMinutes(max(
            (int) config('dispatch.offline_after_silent_minutes', 10),
            (int) config('dispatch.offline_after_silent_with_delivery_minutes', 60),
        ));

        $silentSince = fn ($q, $since) => $q
            ->where(fn ($w) => $w
                ->whereNull('current_location_id')
                ->orWhereNotExists(fn ($l) => $l->select(DB::raw(1))
                    ->from('driver_locations')
                    ->whereColumn('driver_locations.id', 'drivers.current_location_id')
                    ->where('driver_locations.recorded_at', '>', $since)))
            ->where(fn ($w) => $w->whereNull('last_online_at')->orWhere('last_online_at', '<', $since));

        $live = fn ($d) => $d->whereNotIn('stage', [
            DeliveryStage::Delivered->value,
            DeliveryStage::Cancelled->value,
            DeliveryStage::Reassigned->value,
        ]);

        /*
         * Why staging kept drivers "Online" for 12 to 14 hours (report R1):
         * a driver holding any unfinished delivery was skipped, and both
         * drivers were tied to deliveries stuck for days - so this never
         * touched them. A driver on a delivery still gets a long grace
         * (offline_after_silent_with_delivery_minutes) for a dead spot; after
         * that they are offline too, and the stuck delivery itself goes to
         * operations (deliveries:escalate).
         */
        $count = Driver::query()
            ->where('availability', 'online')
            ->where(fn ($q) => $q
                ->where(fn ($free) => $silentSince($free, $cutoff)->whereDoesntHave('deliveries', $live))
                ->orWhere(fn ($busy) => $silentSince($busy, $longCutoff)))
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
