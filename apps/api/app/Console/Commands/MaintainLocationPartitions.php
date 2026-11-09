<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Drivers\LocationPartitions;
use Illuminate\Console\Command;

final class MaintainLocationPartitions extends Command
{
    protected $signature = 'locations:partitions';

    protected $description = 'Create the coming days of position history and drop the expired ones';

    public function handle(LocationPartitions $partitions): int
    {
        $result = $partitions->maintain();

        $this->info(sprintf(
            'Created %d partition(s), dropped %d.',
            count($result['created']),
            count($result['dropped']),
        ));

        return self::SUCCESS;
    }
}
