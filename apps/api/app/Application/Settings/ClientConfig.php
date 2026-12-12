<?php

declare(strict_types=1);

namespace App\Application\Settings;

use App\Application\Features\FeatureFlags;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * Remote settings for the customer and driver apps (enterprise gaps A8):
 * which feature switches they may see, the oldest version still allowed on
 * each phone system, maintenance mode and the support contacts.
 *
 * Defaults in config/client_config.php; what administrators save is laid
 * over them (PlatformSettings, audited). The apps' answer is cached for a
 * minute and dropped the moment something is saved.
 */
final class ClientConfig
{
    public const APPS = ['customer', 'driver'];

    public const PLATFORMS = ['android', 'ios'];

    private const KEY = 'client_config';

    private const CACHE_KEY = 'client-config:v1';

    public function __construct(
        private readonly PlatformSettings $settings,
        private readonly FeatureFlags $flags,
    ) {}

    /**
     * Everything, as stored over the defaults, for the console.
     *
     * @return array{flags: list<string>, versions: array<string, array<string, array{minimum: string, latest: string, force: bool, store_url: ?string}>>, maintenance: array{customer: bool, driver: bool, message_en: string, message_fr: string, until: ?string}, support: array{phone: ?string, email: ?string, whatsapp: ?string}}
     */
    public function settings(): array
    {
        $defaults = $this->defaults();
        $merged = $this->settings->get(self::KEY, $defaults);

        /*
         * Which flags the apps see is stored as name => true/false for every
         * known flag (a map merges cleanly; a list would be merged position
         * by position). Before anyone saves, the configured list applies.
         */
        $chosen = $merged['visible_flags'] ?? null;
        $names = is_array($chosen)
            ? array_keys(array_filter($chosen, fn ($on): bool => $on === true))
            : $defaults['flags'];
        $merged['flags'] = array_values(array_filter($names, fn ($name): bool => is_string($name) && config("features.flags.{$name}") !== null));
        unset($merged['visible_flags']);

        /** @var array{flags: list<string>, versions: array<string, array<string, array{minimum: string, latest: string, force: bool, store_url: ?string}>>, maintenance: array{customer: bool, driver: bool, message_en: string, message_fr: string, until: ?string}, support: array{phone: ?string, email: ?string, whatsapp: ?string}} $merged */
        return $merged;
    }

    /**
     * Save changes. Only the keys given change.
     *
     * @param  array<string, mixed>  $changes  validated by the controller
     */
    public function save(array $changes, User $by): void
    {
        $current = $this->settings();

        foreach (self::APPS as $app) {
            foreach (self::PLATFORMS as $platform) {
                $row = array_replace($current['versions'][$app][$platform], (array) ($changes['versions'][$app][$platform] ?? []));
                if (version_compare((string) $row['latest'], (string) $row['minimum'], '<')) {
                    throw DomainException::of(ErrorCode::ValidationFailed, [
                        "versions.{$app}.{$platform}.latest" => [__('The latest version cannot be lower than the minimum version.')],
                    ]);
                }
            }
        }

        if (array_key_exists('flags', $changes)) {
            $wanted = (array) $changes['flags'];
            foreach ($wanted as $name) {
                if (! is_string($name) || config("features.flags.{$name}") === null) {
                    throw DomainException::of(ErrorCode::ValidationFailed, ['flags' => [__('That feature does not exist.')]]);
                }
            }
            $visible = [];
            foreach (array_keys((array) config('features.flags')) as $name) {
                $visible[$name] = in_array($name, $wanted, true);
            }
            unset($changes['flags']);
            $changes['visible_flags'] = $visible;
        }

        $this->settings->put(self::KEY, [], $changes, $by);
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * The answer the apps get. With app, platform and version, it also says
     * what that copy of the app must do: nothing, suggest an update, or stop
     * until updated.
     *
     * @return array<string, mixed>
     */
    public function forApps(?string $app = null, ?string $platform = null, ?string $version = null): array
    {
        $base = Cache::remember(self::CACHE_KEY, (int) config('client_config.cache_seconds', 60), function (): array {
            $settings = $this->settings();
            $flags = [];
            foreach ($settings['flags'] as $name) {
                $flags[$name] = $this->flags->active($name);
            }

            return [
                'flags' => $flags,
                'versions' => $settings['versions'],
                'maintenance' => $settings['maintenance'],
                'support' => $settings['support'],
            ];
        });

        $maintenance = $base['maintenance'];
        $active = $app === null
            ? $maintenance['customer'] || $maintenance['driver']
            : (bool) ($maintenance[$app] ?? false);

        $update = null;
        if ($app !== null && $platform !== null && $version !== null) {
            $limits = $base['versions'][$app][$platform];
            $belowMinimum = version_compare($version, (string) $limits['minimum'], '<');
            $belowLatest = version_compare($version, (string) $limits['latest'], '<');

            $update = [
                'status' => $belowMinimum && (bool) $limits['force'] ? 'force' : ($belowMinimum || $belowLatest ? 'soft' : 'none'),
                'minimum' => (string) $limits['minimum'],
                'latest' => (string) $limits['latest'],
                'store_url' => $limits['store_url'] ?? null,
            ];
        }

        return [
            'flags' => (object) $base['flags'],
            'versions' => $base['versions'],
            'update' => $update,
            'maintenance' => [
                'active' => $active,
                'customer' => $maintenance['customer'],
                'driver' => $maintenance['driver'],
                'message' => ['en' => (string) $maintenance['message_en'], 'fr' => (string) $maintenance['message_fr']],
                'until' => $maintenance['until'] ?? null,
            ],
            'support' => $base['support'],
            'refresh_after_seconds' => max(60, (int) config('client_config.cache_seconds', 60)),
        ];
    }

    /** @return array<string, mixed> */
    private function defaults(): array
    {
        $versions = [];
        foreach (self::APPS as $app) {
            foreach (self::PLATFORMS as $platform) {
                $row = (array) config("client_config.versions.{$app}.{$platform}");
                $versions[$app][$platform] = [
                    'minimum' => (string) ($row['minimum'] ?? '1.0.0'),
                    'latest' => (string) ($row['latest'] ?? '1.0.0'),
                    'force' => (bool) ($row['force'] ?? true),
                    'store_url' => isset($row['store_url']) && $row['store_url'] !== '' ? (string) $row['store_url'] : null,
                ];
            }
        }

        return [
            'flags' => array_values((array) config('client_config.flags', [])),
            'versions' => $versions,
            'maintenance' => [
                'customer' => (bool) config('client_config.maintenance.customer', false),
                'driver' => (bool) config('client_config.maintenance.driver', false),
                'message_en' => (string) config('client_config.maintenance.message_en'),
                'message_fr' => (string) config('client_config.maintenance.message_fr'),
                'until' => config('client_config.maintenance.until'),
            ],
            'support' => [
                'phone' => config('client_config.support.phone'),
                'email' => config('client_config.support.email'),
                'whatsapp' => config('client_config.support.whatsapp'),
            ],
        ];
    }
}
