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

    /**
     * The rows of the customer app's Home that the console can order and
     * switch off (admin design 2027, Marketing). The restaurant list always
     * comes last and is not one of them.
     */
    public const HOME_ROWS = ['banners', 'recent_searches', 'your_usual', 'offers', 'points', 'cuisines', 'picked_for_you', 'order_again'];

    private const KEY = 'client_config';

    private const CACHE_KEY = 'client-config:v2';

    public function __construct(
        private readonly PlatformSettings $settings,
        private readonly FeatureFlags $flags,
    ) {}

    /**
     * Everything, as stored over the defaults, for the console.
     *
     * @return array{flags: list<string>, versions: array<string, array<string, array{minimum: string, latest: string, force: bool, store_url: ?string}>>, maintenance: array{customer: bool, driver: bool, message_en: string, message_fr: string, until: ?string}, support: array{phone: ?string, email: ?string, whatsapp: ?string}, home_rows: list<array{key: string, on: bool}>}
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
        $merged['home_rows'] = $this->homeRows((array) ($merged['home_rows'] ?? []));

        /** @var array{flags: list<string>, versions: array<string, array<string, array{minimum: string, latest: string, force: bool, store_url: ?string}>>, maintenance: array{customer: bool, driver: bool, message_en: string, message_fr: string, until: ?string}, support: array{phone: ?string, email: ?string, whatsapp: ?string}, home_rows: list<array{key: string, on: bool}>} $merged */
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

        if (array_key_exists('home_rows', $changes)) {
            // Stored as key => position and on/off: a map merges cleanly.
            $rows = [];
            foreach (array_values((array) $changes['home_rows']) as $position => $row) {
                $rows[(string) $row['key']] = ['position' => $position, 'on' => (bool) $row['on']];
            }
            $changes['home_rows'] = $rows;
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
                'home_rows' => array_values(array_map(fn (array $row): string => $row['key'], array_filter($settings['home_rows'], fn (array $row): bool => $row['on']))),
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
            // The Home rows to show, in order; a row not listed is hidden.
            'home' => ['rows' => $base['home_rows']],
            'refresh_after_seconds' => max(60, (int) config('client_config.cache_seconds', 60)),
        ];
    }

    /**
     * Every known Home row in its saved order, a row never saved after the
     * others, switched on.
     *
     * @param  array<mixed>  $stored
     * @return list<array{key: string, on: bool}>
     */
    private function homeRows(array $stored): array
    {
        $rows = [];
        foreach (self::HOME_ROWS as $index => $key) {
            $saved = is_array($stored[$key] ?? null) ? $stored[$key] : [];
            $rows[] = [
                'key' => $key,
                'on' => (bool) ($saved['on'] ?? true),
                'position' => is_numeric($saved['position'] ?? null) ? (int) $saved['position'] : 100 + $index,
            ];
        }
        usort($rows, fn (array $a, array $b): int => $a['position'] <=> $b['position']);

        return array_map(fn (array $row): array => ['key' => $row['key'], 'on' => $row['on']], $rows);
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
