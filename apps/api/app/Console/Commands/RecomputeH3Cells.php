<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Providers\H3Index;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Recompute stored map cells from their coordinates at the configured
 * resolution (audit G-178), after DISPATCH_H3_RESOLUTION changes.
 */
final class RecomputeH3Cells extends Command
{
    protected $signature = 'h3:recompute';

    protected $description = 'Recompute branch and address map cells at the configured resolution';

    public function handle(H3Index $h3): int
    {
        $resolution = (int) config('dispatch.h3.resolution');

        foreach (['branches', 'customer_addresses'] as $table) {
            $changed = 0;

            DB::table($table)->select(['id', 'lat', 'lng', 'h3_cell'])->orderBy('id')
                ->chunkById(500, function ($rows) use ($table, $h3, $resolution, &$changed): void {
                    foreach ($rows as $row) {
                        $cell = $h3->latLngToCell((float) $row->lat, (float) $row->lng, $resolution);
                        if ($cell !== $row->h3_cell) {
                            DB::table($table)->where('id', $row->id)->update(['h3_cell' => $cell]);
                            $changed++;
                        }
                    }
                });

            $this->info("{$table}: {$changed} cells updated.");
        }

        return self::SUCCESS;
    }
}
