<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * A live server must not trust localhost (audit NF-078).
 *
 * The allowed browser origins (CORS) and the cookie-session hosts fall back
 * to the portal addresses, and on a laptop to localhost. A live server left
 * with a localhost entry would refuse every browser call from the real
 * portals in ways that are hard to trace. The container entrypoint runs this
 * before the API, workers or scheduler start, and a failure stops the
 * container with a message naming the setting to fix.
 *
 * Only production is judged; elsewhere localhost is the point.
 */
final class CheckOrigins extends Command
{
    protected $signature = 'ops:check-origins';

    protected $description = 'Fail on a production server whose CORS origins or cookie-session hosts are empty or localhost';

    public function handle(): int
    {
        $problems = self::problems();

        if (! app()->isProduction() || $problems === []) {
            $this->line('Origins ok.');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        return self::FAILURE;
    }

    /** @return list<string> what is wrong, whatever the environment */
    public static function problems(): array
    {
        $local = fn (string $entry): bool => (bool) preg_match('~^(https?://)?(localhost|127\\.|\\[?::1\\]?)~i', trim($entry));
        $problems = [];

        foreach ([
            'cors.allowed_origins' => 'CORS_ALLOWED_ORIGINS (or OWNER_PORTAL_URL / ADMIN_PORTAL_URL)',
            'sanctum.stateful' => 'SANCTUM_STATEFUL_DOMAINS (or OWNER_PORTAL_URL / ADMIN_PORTAL_URL)',
        ] as $key => $setting) {
            $entries = array_values(array_filter((array) config($key), fn ($e): bool => is_string($e) && trim($e) !== ''));

            if ($entries === [] || array_filter($entries, $local) !== []) {
                $problems[] = "{$key} is empty or points at localhost on a production server. Set {$setting} to the real portal addresses.";
            }
        }

        return $problems;
    }
}
