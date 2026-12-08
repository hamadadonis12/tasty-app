<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Devices\PushResultHandler;
use Illuminate\Console\Command;

/**
 * Forgets the push tokens reported dead in each finished window, unless the
 * sender looked broken in that window (PR #50 review 2; see
 * PushResultHandler).
 */
final class SettlePushResults extends Command
{
    protected $signature = 'push:settle-results';

    protected $description = 'Forget tokens reported unregistered, unless their sender looked misconfigured';

    public function handle(PushResultHandler $handler): int
    {
        $result = $handler->settle();

        if ($result['forgotten'] > 0 || $result['kept'] > 0) {
            $this->info("{$result['forgotten']} token(s) forgotten, {$result['kept']} kept.");
        }

        return self::SUCCESS;
    }
}
