<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Dispatch\DispatchService;
use App\Models\Order;
use Illuminate\Console\Command;

/**
 * Put a seeded demo order in front of a driver.
 *
 * In production an order reaches dispatch through the kitchen marking it ready
 * and a queued job picking it up. The demo walkthrough needs that moment to
 * happen on cue, so this triggers the same service the job would - it does not
 * create an offer itself, and it cannot choose who gets one.
 *
 * Local and testing only, and only for seeded demo references, for the same
 * reasons as the handover-code endpoint.
 */
final class DispatchDemoOrder extends Command
{
    protected $signature = 'demo:dispatch {reference=TL-DEMO01}';

    protected $description = 'Run dispatch for a seeded demo order';

    public function handle(DispatchService $dispatch): int
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->error('demo:dispatch only runs in local or testing environments.');

            return self::FAILURE;
        }

        $reference = (string) $this->argument('reference');
        $prefix = (string) config('demo.order_reference_prefix');

        if (! str_starts_with($reference, $prefix)) {
            $this->error("This command only dispatches seeded demo orders ({$prefix}…).");

            return self::FAILURE;
        }

        $order = Order::where('reference', $reference)->with('branch')->first();

        if ($order === null) {
            $this->error("No order found with reference {$reference}. Run demo:seed first.");

            return self::FAILURE;
        }

        $delivery = $dispatch->dispatch($order);
        $offers = $delivery->offers()->where('status', 'offered')->with('driver.user')->get();

        if ($offers->isEmpty()) {
            $attempt = $delivery->attempts()->latest('id')->with('rejections.driver.user')->first();

            $this->warn("No driver was offered {$reference}.");

            if ($attempt !== null) {
                $this->line("  Rings searched: {$attempt->ring_reached}");

                // The reason each driver was excluded, so this is debuggable
                // rather than just disappointing.
                foreach ($attempt->rejections as $rejection) {
                    $this->line("  {$rejection->driver->user->name}: {$rejection->reason}");
                }
            }

            return self::FAILURE;
        }

        foreach ($offers as $offer) {
            $this->info(sprintf(
                'Offered to %s (rank %d, expires %s)',
                $offer->driver->user->name,
                $offer->rank,
                $offer->expires_at->toIso8601String(),
            ));
        }

        $this->line("Delivery: {$delivery->public_id}");

        return self::SUCCESS;
    }
}
