<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Application\Integrations\PosSandbox;
use Illuminate\Database\Seeder;

/**
 * The demo restaurant POS companies test against
 * (docs/integrations/pos-api.md, "Sandbox"): "TastyLife POS Sandbox", one
 * branch, a small menu whose dishes carry POS ids (PLU-1001...). Pending, so
 * customers never see it. Safe to run again: it is made once.
 *
 *   php artisan db:seed --class=PosSandboxSeeder
 *
 * Credentials for a POS company: php artisan pos:sandbox-issue <partner app id>.
 */
final class PosSandboxSeeder extends Seeder
{
    public function run(PosSandbox $sandbox): void
    {
        $branch = $sandbox->demoBranch();
        $this->command?->info("POS sandbox branch ready: {$branch->public_id}");
    }
}
