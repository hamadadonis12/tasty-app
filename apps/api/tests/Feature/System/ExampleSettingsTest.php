<?php

declare(strict_types=1);

namespace Tests\Feature\System;

use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The example settings list only what the code reads (audit NF-077), so an
 * operator never fills in a provider setting that does nothing.
 */
final class ExampleSettingsTest extends TestCase
{
    /** Read by a package's own configuration rather than config/*.php. */
    private const READ_BY_PACKAGES = ['BCRYPT_ROUNDS', 'SENTRY_LARAVEL_DSN', 'SENTRY_TRACES_SAMPLE_RATE'];

    #[Test]
    public function every_setting_in_the_api_example_is_read(): void
    {
        $read = $this->namesIn(array_merge(
            glob(base_path('config/*.php')) ?: [],
            [base_path('bootstrap/app.php'), base_path('docker-entrypoint.sh')],
        ));

        $unread = array_diff($this->exampleNames(base_path('.env.example')), $read, self::READ_BY_PACKAGES);

        $this->assertSame([], array_values($unread), 'apps/api/.env.example lists settings nothing reads.');
    }

    #[Test]
    public function every_setting_in_the_deploy_example_is_used(): void
    {
        $deploy = dirname(base_path(), 2).'/deploy';

        if (! is_dir($deploy)) {
            $this->markTestSkipped('deploy/ is not beside the API here.');
        }

        // The stack, its optional monitoring and staging parts, the release
        // and backup scripts and the edge (audits G-59, G-62, G-63, G-68).
        $used = $this->namesIn(array_merge(
            glob($deploy.'/compose*.yml') ?: [],
            glob($deploy.'/*.sh') ?: [],
            // The admin VPN's scripts (docs/ops/admin-vpn.md).
            glob($deploy.'/vpn/*.sh') ?: [],
            glob($deploy.'/caddy/*.caddy') ?: [],
            [$deploy.'/Caddyfile', $deploy.'/tl'],
        ));
        $unused = array_diff($this->exampleNames($deploy.'/.env.example'), $used);

        $this->assertSame([], array_values($unused), 'deploy/.env.example lists settings nothing uses.');
    }

    /** @return list<string> */
    private function exampleNames(string $file): array
    {
        preg_match_all('/^#?\s*([A-Z][A-Z0-9_]+)=/m', (string) file_get_contents($file), $m);

        return array_values(array_unique($m[1]));
    }

    /**
     * @param  list<string>  $files
     * @return list<string>
     */
    private function namesIn(array $files): array
    {
        $names = [];

        foreach ($files as $file) {
            preg_match_all('/\b[A-Z][A-Z0-9_]{2,}\b/', (string) @file_get_contents($file), $m);
            $names = array_merge($names, $m[0]);
        }

        return array_values(array_unique($names));
    }
}
