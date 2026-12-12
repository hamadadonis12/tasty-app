<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Application\Integrations\PosSandbox;
use App\Application\Partners\PartnerScopes;
use App\Models\Branch;
use App\Models\PartnerApp;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Sandbox credentials for a POS company (docs/integrations/pos-api.md,
 * "Quick start"): a test location, an API key and a webhook signing secret,
 * printed once. With --postman=<path>, also a filled Postman environment;
 * write it outside the repository, it holds the key.
 *
 *   php artisan pos:sandbox-issue <partner app id or name> [--branch=<branch id>] [--webhook-url=https://...] [--postman=/tmp/env.json]
 */
final class IssuePosSandboxCredentials extends Command
{
    protected $signature = 'pos:sandbox-issue
        {partner : The POS provider: its partner app id, or its exact name}
        {--branch= : A branch id for the test location (default: the demo restaurant "TastyLife POS Sandbox")}
        {--webhook-url= : The POS\'s webhook address (https), if it has one already}
        {--postman= : Write a filled Postman environment to this path (outside git)}
        {--grant : Give the partner app the pos:integrate scope if it lacks it}';

    protected $description = 'Create a POS sandbox location, API key and webhook secret, and print them once';

    public function handle(PosSandbox $sandbox): int
    {
        $name = (string) $this->argument('partner');
        $provider = (Str::isUuid($name) ? PartnerApp::query()->where('public_id', $name)->first() : null)
            ?? PartnerApp::query()->where('name', $name)->first();

        if ($provider === null) {
            $this->error("No partner app \"{$name}\". Create it in the admin console (Partners) first.");

            return self::FAILURE;
        }

        if (! in_array(PartnerScopes::POS, (array) $provider->scopes, true)) {
            if (! (bool) $this->option('grant')) {
                $this->error('This partner app lacks the pos:integrate scope. Add it in the admin console, or run again with --grant.');

                return self::FAILURE;
            }
            $provider->forceFill(['scopes' => array_values(array_unique([...(array) $provider->scopes, PartnerScopes::POS]))])->save();
        }

        $by = User::role('tastylife_admin')->orderBy('id')->first();
        if (! $by instanceof User) {
            $this->error('No TastyLife administrator account exists to record this under.');

            return self::FAILURE;
        }

        $branch = null;
        if ($this->option('branch')) {
            $branch = Branch::query()->where('public_id', (string) $this->option('branch'))->first();
            if ($branch === null) {
                $this->error('No such branch.');

                return self::FAILURE;
            }
        }

        $postman = $this->option('postman');
        if (is_string($postman) && $postman !== '' && self::insideRepository($postman)) {
            $this->error('Write the Postman environment outside the repository: it holds the API key.');

            return self::FAILURE;
        }

        $issued = $sandbox->issue($provider, $by, $branch, $this->option('webhook-url') ? (string) $this->option('webhook-url') : null);

        $this->info('POS sandbox credentials - shown once, keep them safe:');
        $this->table(['', ''], [
            ['Base URL', $issued['base_url']],
            ['Location id', $issued['location_id']],
            ['API key', $issued['api_key']],
            ['Webhook signing secret', (string) $issued['webhook_secret']],
            ['Webhook address', $issued['webhook_url'] ?? '(not set: set it in the admin console, Integrations)'],
        ]);

        if (is_string($postman) && $postman !== '') {
            file_put_contents($postman, json_encode(PosSandbox::postmanEnvironment($issued), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
            @chmod($postman, 0600);
            $this->info("Postman environment written to {$postman}");
        }

        return self::SUCCESS;
    }

    private static function insideRepository(string $path): bool
    {
        $dir = realpath(dirname($path));
        $repo = realpath(base_path('../..'));

        return $dir !== false && $repo !== false && str_starts_with($dir.'/', $repo.'/');
    }
}
