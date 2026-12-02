<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Database\Seeders\DemoSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;

/**
 * One command to build or rebuild the demo.
 */
final class SeedDemo extends Command
{
    protected $signature = 'demo:seed {--fresh : Drop every table and migrate before seeding}';

    protected $description = 'Seed the repeatable TastyLife demo dataset';

    public function handle(): int
    {
        /*
         * Refuse outside local and testing.
         *
         * This command creates accounts with a known shared password. Running
         * it against anything else would be handing out working credentials,
         * and --fresh would drop the data first.
         */
        if (! app()->environment(['local', 'testing'])) {
            $this->error('demo:seed only runs in local or testing environments.');
            $this->line('It creates accounts with a shared, documented password.');

            return self::FAILURE;
        }

        if ($this->option('fresh')) {
            $this->warn('Dropping all tables and re-migrating.');
            Artisan::call('migrate:fresh', ['--force' => true], $this->output);
        }

        $this->call('db:seed', ['--class' => DemoSeeder::class, '--force' => true]);

        return self::SUCCESS;
    }
}
