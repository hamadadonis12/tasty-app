<?php

declare(strict_types=1);

namespace App\Application\Monitoring;

use App\Application\Audit\AuditLogger;
use App\Application\Settings\PlatformSettings;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\StatusAlert;
use App\Models\StatusIncident;
use App\Models\StatusIncidentUpdate;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * The public status page (enterprise gaps A8; docs/ops/status-page.md).
 *
 * Each component's state comes from, in order:
 *  1. an administrator's override on the console ("we know, it's fine");
 *  2. the worst alert firing for it, from Alertmanager's webhook;
 *  3. an open maintenance note naming it;
 *  4. otherwise "operational".
 *
 * Every change rewrites a copy of the page's data on the public storage
 * disk, which Caddy serves on the status site when the API itself cannot
 * answer - the moment a status page matters most.
 */
final class StatusPage
{
    public const STATES = ['operational', 'degraded', 'partial_outage', 'major_outage', 'maintenance'];

    public const INCIDENT_STATUSES = ['investigating', 'identified', 'monitoring', 'resolved'];

    public const IMPACTS = ['minor', 'major', 'maintenance'];

    private const SETTINGS_KEY = 'status_page';

    private const CACHE_KEY = 'status-page:v1';

    /** Worst first. */
    private const RANK = ['major_outage' => 4, 'partial_outage' => 3, 'degraded' => 2, 'maintenance' => 1, 'operational' => 0];

    public function __construct(
        private readonly PlatformSettings $settings,
        private readonly AuditLogger $audit,
    ) {}

    /** @return list<string> */
    public function componentKeys(): array
    {
        return array_keys((array) config('status_page.components'));
    }

    /**
     * Take in Alertmanager's webhook body (version 4). Alerts that touch no
     * public component are ignored.
     *
     * @param  array<string, mixed>  $payload
     * @return int alerts recorded
     */
    public function receiveAlerts(array $payload): int
    {
        $recorded = 0;

        foreach ((array) ($payload['alerts'] ?? []) as $alert) {
            if (! is_array($alert)) {
                continue;
            }

            $labels = (array) ($alert['labels'] ?? []);
            $name = (string) ($labels['alertname'] ?? '');
            $component = $this->componentFor($name, isset($labels['component']) ? (string) $labels['component'] : null);
            $fingerprint = (string) ($alert['fingerprint'] ?? '');

            if ($component === null || $fingerprint === '' || strlen($fingerprint) > 64) {
                continue;
            }

            $state = ($alert['status'] ?? '') === 'resolved' ? 'resolved' : 'firing';

            StatusAlert::query()->updateOrCreate(['fingerprint' => $fingerprint], [
                'alertname' => mb_substr($name, 0, 120),
                'component' => $component,
                'severity' => isset($labels['severity']) ? mb_substr((string) $labels['severity'], 0, 16) : null,
                'state' => $state,
                'summary' => isset($alert['annotations']['summary']) ? mb_substr((string) $alert['annotations']['summary'], 0, 500) : null,
                'starts_at' => self::time($alert['startsAt'] ?? null),
                'ends_at' => $state === 'resolved' ? (self::time($alert['endsAt'] ?? null) ?? now()) : null,
            ]);
            $recorded++;
        }

        // Resolved alerts are only history; a week is plenty.
        StatusAlert::query()->where('state', 'resolved')->where('updated_at', '<', now()->subDays(7))->delete();

        $this->changed();

        return $recorded;
    }

    /** @param  ?string  $state  null clears the override */
    public function overrideComponent(string $component, ?string $state, ?string $note, User $by): void
    {
        if (! in_array($component, $this->componentKeys(), true)) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $this->settings->put(self::SETTINGS_KEY, [], ['overrides' => [$component => ['state' => $state, 'note' => $state === null ? null : $note]]], $by);
        $this->changed();
    }

    /**
     * @param  array{title_en: string, title_fr: string, impact: string, status: string, components: list<string>, body_en: string, body_fr: string}  $data
     */
    public function openIncident(array $data, User $by): StatusIncident
    {
        $incident = DB::transaction(function () use ($data, $by): StatusIncident {
            $incident = StatusIncident::create([
                'title_en' => $data['title_en'],
                'title_fr' => $data['title_fr'],
                'impact' => $data['impact'],
                'status' => $data['status'],
                'components' => array_values(array_intersect($data['components'], $this->componentKeys())),
                'created_by' => $by->id,
                'resolved_at' => $data['status'] === 'resolved' ? now() : null,
            ]);
            $incident->updates()->create([
                'status' => $data['status'], 'body_en' => $data['body_en'], 'body_fr' => $data['body_fr'], 'created_by' => $by->id,
            ]);
            $this->audit->record('status.incident_opened', $incident, $by, null, null, $incident->only(['title_en', 'impact', 'status', 'components']));

            return $incident;
        });

        $this->changed();

        return $incident;
    }

    /**
     * @param  array{status: string, body_en: string, body_fr: string, impact?: string, components?: list<string>}  $data
     */
    public function addUpdate(StatusIncident $incident, array $data, User $by): void
    {
        DB::transaction(function () use ($incident, $data, $by): void {
            $before = $incident->only(['status', 'impact', 'components']);
            $incident->forceFill(array_filter([
                'status' => $data['status'],
                'impact' => $data['impact'] ?? null,
                'components' => isset($data['components']) ? array_values(array_intersect($data['components'], $this->componentKeys())) : null,
            ], fn ($v): bool => $v !== null));
            $incident->resolved_at = $data['status'] === 'resolved' ? ($incident->resolved_at ?? now()) : null;
            $incident->save();
            $incident->updates()->create([
                'status' => $data['status'], 'body_en' => $data['body_en'], 'body_fr' => $data['body_fr'], 'created_by' => $by->id,
            ]);
            $this->audit->record('status.incident_updated', $incident, $by, null, $before, $incident->only(['status', 'impact', 'components']));
        });

        $this->changed();
    }

    /**
     * The public data, as the status site shows it.
     *
     * @return array<string, mixed>
     */
    public function public(): array
    {
        return Cache::remember(self::CACHE_KEY, 30, fn (): array => $this->build());
    }

    /**
     * The console's view: the public data plus what is behind each state.
     *
     * @return array<string, mixed>
     */
    public function forAdmin(): array
    {
        $overrides = (array) ($this->settings->get(self::SETTINGS_KEY, [])['overrides'] ?? []);

        return $this->build() + [
            'firing_alerts' => StatusAlert::query()->where('state', 'firing')->orderByDesc('starts_at')->get()
                ->map(fn (StatusAlert $a): array => [
                    'alertname' => $a->alertname, 'component' => $a->component, 'severity' => $a->severity,
                    'summary' => $a->summary, 'starts_at' => $a->starts_at?->toIso8601String(),
                ])->values()->all(),
            'overrides' => collect($this->componentKeys())->mapWithKeys(fn (string $key): array => [
                $key => ['state' => $overrides[$key]['state'] ?? null, 'note' => $overrides[$key]['note'] ?? null],
            ])->all(),
            'webhook_configured' => (string) config('status_page.webhook_token') !== '',
        ];
    }

    public function incident(string $publicId): StatusIncident
    {
        return StatusIncident::query()->where('public_id', $publicId)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    /** @return array<string, mixed> */
    private function build(): array
    {
        $overrides = (array) ($this->settings->get(self::SETTINGS_KEY, [])['overrides'] ?? []);
        $firing = StatusAlert::query()->where('state', 'firing')->get(['component', 'severity']);
        $severityStates = (array) config('status_page.severity_states');

        $incidents = StatusIncident::query()
            ->where(fn ($q) => $q->where('status', '!=', 'resolved')
                ->orWhere('resolved_at', '>=', now()->subDays((int) config('status_page.resolved_days', 14))))
            ->with(['updates' => fn ($q) => $q->orderByDesc('created_at')->orderByDesc('id')])
            ->orderByRaw("status = 'resolved'")->orderByDesc('created_at')->limit(50)->get();

        $components = [];
        foreach ((array) config('status_page.components') as $key => $component) {
            $override = $overrides[$key]['state'] ?? null;

            $fromAlerts = 'operational';
            foreach ($firing->where('component', $key) as $alert) {
                $state = $severityStates[(string) $alert->severity] ?? 'degraded';
                if (self::RANK[$state] > self::RANK[$fromAlerts]) {
                    $fromAlerts = $state;
                }
            }

            $inMaintenance = $incidents->contains(fn (StatusIncident $i): bool => $i->status !== 'resolved'
                && $i->impact === 'maintenance' && in_array($key, (array) $i->components, true));

            $state = is_string($override) && in_array($override, self::STATES, true)
                ? $override
                : ($fromAlerts !== 'operational' ? $fromAlerts : ($inMaintenance ? 'maintenance' : 'operational'));

            $components[] = [
                'key' => (string) $key,
                'name' => ['en' => (string) $component['name_en'], 'fr' => (string) $component['name_fr']],
                'state' => $state,
                'note' => is_string($override) ? ($overrides[$key]['note'] ?? null) : null,
            ];
        }

        $overall = 'operational';
        foreach ($components as $c) {
            if (self::RANK[$c['state']] > self::RANK[$overall]) {
                $overall = $c['state'];
            }
        }

        return [
            'updated_at' => now()->toIso8601String(),
            'overall' => $overall,
            'components' => $components,
            'incidents' => $incidents->map(fn (StatusIncident $i): array => [
                'id' => (string) $i->public_id,
                'title' => ['en' => $i->title_en, 'fr' => $i->title_fr],
                'impact' => $i->impact,
                'status' => $i->status,
                'components' => $i->components,
                'started_at' => $i->created_at?->toIso8601String(),
                'resolved_at' => $i->resolved_at?->toIso8601String(),
                'updates' => $i->updates->map(fn (StatusIncidentUpdate $u): array => [
                    'status' => $u->status,
                    'body' => ['en' => $u->body_en, 'fr' => $u->body_fr],
                    'at' => $u->created_at?->toIso8601String(),
                ])->values()->all(),
            ])->values()->all(),
        ];
    }

    private function componentFor(string $alertname, ?string $label): ?string
    {
        $keys = $this->componentKeys();

        if ($label !== null && in_array($label, $keys, true)) {
            return $label;
        }

        foreach ((array) config('status_page.components') as $key => $component) {
            if (in_array($alertname, (array) ($component['alerts'] ?? []), true)) {
                return (string) $key;
            }
        }

        return null;
    }

    /** Drop the cached copy and rewrite the file Caddy falls back to. */
    private function changed(): void
    {
        Cache::forget(self::CACHE_KEY);

        try {
            Storage::disk('public')->put((string) config('status_page.snapshot_path'), (string) json_encode(
                $this->build() + ['snapshot' => true],
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
            ));
        } catch (\Throwable $e) {
            // The page still works from the API; only the fallback copy is old.
            Log::warning('status_page.snapshot_failed', ['error' => $e->getMessage()]);
        }
    }

    private static function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '' || str_starts_with($value, '0001-')) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
