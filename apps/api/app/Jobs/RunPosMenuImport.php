<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Application\Integrations\PosMenuPush;
use App\Models\PosMenuImport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Applies a menu sent by a POS (docs/integrations/pos-api.md, "Menu push"),
 * in the background: a big menu with images takes longer than a POS should
 * wait for an answer. The POS reads the result from the import's status
 * endpoint. Started only once: a second run of the same import does nothing.
 */
final class RunPosMenuImport implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(public readonly int $importId)
    {
        $this->afterCommit();
    }

    public function handle(PosMenuPush $push): void
    {
        $import = PosMenuImport::query()->find($this->importId);

        if ($import !== null) {
            $push->run($import);
        }
    }
}
