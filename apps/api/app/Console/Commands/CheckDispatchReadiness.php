<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Domain\Dispatch\Exceptions\H3NotConfiguredException;
use App\Domain\Providers\H3Index;
use App\Infrastructure\Dispatch\FfiH3Index;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Readiness check for the dispatch stack.
 *
 * Run it on container start and in CI. It exists because the failure it
 * catches is invisible otherwise: ffi.enable defaults to "preload" in most
 * builds, which permits FFI on the command line and blocks it under every web
 * SAPI - so the whole test suite passes while the running API answers 503 to
 * every dispatch request. A check that only ran under CLI would have the same
 * blind spot, which is why it reports the SAPI it ran under.
 */
final class CheckDispatchReadiness extends Command
{
    protected $signature = 'dispatch:check {--json : Machine-readable output}';

    protected $description = 'Verify H3, the database and Redis are ready for dispatch';

    public function handle(): int
    {
        $checks = [
            'php_sapi' => ['ok' => true, 'detail' => PHP_SAPI],
            'ffi_extension' => $this->check(fn (): string => extension_loaded('FFI')
                ? 'loaded'
                : throw new \RuntimeException('The FFI extension is not loaded.')),
            'ffi_enable' => $this->checkFfiEnable(),
            'h3' => $this->checkH3(),
            'database' => $this->check(fn (): string => DB::connection()->getPdo() !== null
                ? DB::connection()->getDatabaseName()
                : 'unavailable'),
            'database_timezone' => $this->checkDatabaseTimezone(),
            'redis' => $this->check(fn (): string => (string) Redis::connection()->ping()),
            'stored_cells' => $this->check(fn (): string => $this->checkStoredCells()),
        ];

        $failed = collect($checks)->reject(fn (array $c): bool => $c['ok']);

        if ($this->option('json')) {
            $this->line(json_encode(['ready' => $failed->isEmpty(), 'checks' => $checks], JSON_PRETTY_PRINT));

            return $failed->isEmpty() ? self::SUCCESS : self::FAILURE;
        }

        foreach ($checks as $name => $result) {
            $this->line(sprintf(
                '%s %-20s %s',
                $result['ok'] ? '<info>OK  </info>' : '<error>FAIL</error>',
                $name,
                $result['detail'],
            ));
        }

        if ($failed->isNotEmpty()) {
            $this->newLine();
            $this->error('Dispatch is NOT ready. Fix the failures above before serving traffic.');
            $this->line('Dispatch will refuse to run rather than fall back to radius matching.');

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Dispatch is ready.');

        return self::SUCCESS;
    }

    /**
     * ffi.enable must be truthy, even when this check is passing under CLI.
     *
     * This is the false green the whole command exists to prevent. FFI is
     * always available to the CLI SAPI, so a container entrypoint running
     * `dispatch:check` would report a healthy H3 and then hand traffic to
     * php-fpm, where ffi.enable="preload" blocks it and every dispatch request
     * answers 503. The check runs under a different SAPI than the thing it is
     * vouching for, so it has to judge the setting rather than its own
     * experience of it.
     */
    /**
     * Branches and addresses were stored at the resolution configured now
     * (audit G-178). After a change of DISPATCH_H3_RESOLUTION the old cells
     * no longer match anything a driver reports, and dispatch quietly found
     * nobody.
     */
    private function checkStoredCells(): string
    {
        $wanted = (int) config('dispatch.h3.resolution');
        $wrong = [];

        foreach (['branches', 'customer_addresses'] as $table) {
            // Before the first migration there is nothing stored to check.
            if (! Schema::hasTable($table)) {
                continue;
            }

            $cells = DB::table($table)->whereNotNull('h3_cell')->distinct()->limit(500)->pluck('h3_cell');

            foreach ($cells as $cell) {
                if (self::resolutionOf((string) $cell) !== $wanted) {
                    $wrong[$table] = ($wrong[$table] ?? 0) + 1;
                }
            }
        }

        if ($wrong !== []) {
            throw new \RuntimeException(sprintf(
                'Stored cells are not at resolution %d (%s). Recompute them: php artisan h3:recompute.',
                $wanted,
                collect($wrong)->map(fn (int $n, string $t): string => "{$t}: {$n}")->implode(', '),
            ));
        }

        return "all at resolution {$wanted}";
    }

    /** An H3 cell's resolution lives in bits 52-55 of its 64-bit index. */
    public static function resolutionOf(string $cell): int
    {
        return (int) ((hexdec($cell) >> 52) & 0xF);
    }

    private function checkFfiEnable(): array
    {
        $value = (string) ini_get('ffi.enable');

        if (in_array(strtolower($value), ['1', 'true', 'on'], true)) {
            return ['ok' => true, 'detail' => $value];
        }

        return [
            'ok' => false,
            'detail' => sprintf(
                'ffi.enable="%s" permits FFI under CLI but blocks it under web SAPIs, so H3 will fail '
                .'for served requests even though this check ran from the command line. '
                .'Set ffi.enable=1 in php.ini, or preload the bindings with opcache.preload.',
                $value === '' ? '(unset)' : $value,
            ),
        ];
    }

    /**
     * H3 is verified by doing real work, not by asking whether it loaded.
     *
     * A library that loads but returns nonsense is worse than one that fails,
     * so this converts a known Kinshasa coordinate and checks the answer has
     * the shape the schema stores.
     */
    private function checkH3(): array
    {
        try {
            $h3 = app(H3Index::class);

            if ($h3 instanceof FfiH3Index && ($failure = $h3->diagnose()) !== null) {
                return ['ok' => false, 'detail' => '['.$failure->reason.'] '.$failure->getMessage()];
            }

            $cell = $h3->latLngToCell(-4.3167, 15.3000, (int) config('dispatch.h3.resolution'));

            if (! preg_match('/^[0-9a-f]{15}$/', $cell)) {
                return ['ok' => false, 'detail' => "H3 returned an unexpected cell format: {$cell}"];
            }

            $neighbours = $h3->gridDisk($cell, 1);

            if (count($neighbours) !== 7) {
                return ['ok' => false, 'detail' => 'H3 grid arithmetic is wrong: expected 7 cells in ring 1, got '.count($neighbours)];
            }

            return ['ok' => true, 'detail' => "resolution {$h3->averageEdgeKm((int) config('dispatch.h3.resolution'))}km edge, sample cell {$cell}"];
        } catch (H3NotConfiguredException $e) {
            return ['ok' => false, 'detail' => '['.$e->reason.'] '.$e->getMessage()];
        } catch (Throwable $e) {
            return ['ok' => false, 'detail' => $e->getMessage()];
        }
    }

    /**
     * The session must be UTC.
     *
     * The schema stores naive UTC in timestamp columns, so a connection that
     * inherited the host's zone makes every now() comparison wrong by the
     * local offset - which reads as offers expiring before they are created.
     */
    private function checkDatabaseTimezone(): array
    {
        try {
            $tz = DB::selectOne("select current_setting('TimeZone') as tz")->tz;

            return $tz === 'UTC'
                ? ['ok' => true, 'detail' => 'UTC']
                : ['ok' => false, 'detail' => "Session timezone is {$tz}, expected UTC. Set DB_TIMEZONE=UTC."];
        } catch (Throwable $e) {
            return ['ok' => false, 'detail' => $e->getMessage()];
        }
    }

    private function check(callable $probe): array
    {
        try {
            return ['ok' => true, 'detail' => (string) $probe()];
        } catch (Throwable $e) {
            return ['ok' => false, 'detail' => $e->getMessage()];
        }
    }
}
