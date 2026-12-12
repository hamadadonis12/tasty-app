<?php

declare(strict_types=1);

namespace App\Application\Partners;

use App\Application\Audit\AuditLogger;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\PartnerApiKey;
use App\Models\PartnerApp;
use App\Models\PartnerWebhookDelivery;
use App\Models\PartnerWebhookEndpoint;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Partner apps, their keys and their webhook endpoints, as administrators
 * manage them (tracker G-126). Every change is written to the audit trail;
 * keys and signing secrets never are.
 */
final class PartnerApps
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly WebhookUrlGuard $urls,
    ) {}

    /**
     * @param  array{name: string, description?: ?string, scopes: list<string>, platform_wide?: bool, restaurant_ids?: list<string>, active?: bool}  $data
     */
    public function create(array $data, User $by): PartnerApp
    {
        return DB::transaction(function () use ($data, $by): PartnerApp {
            $app = PartnerApp::create([
                'name' => $data['name'],
                'description' => $data['description'] ?? null,
                'scopes' => array_values(array_unique($data['scopes'])),
                'platform_wide' => (bool) ($data['platform_wide'] ?? false),
                'active' => (bool) ($data['active'] ?? true),
                'created_by' => $by->id,
            ]);

            $this->setRestaurants($app, $data['restaurant_ids'] ?? []);
            $this->audit->record('partner.app.created', $app, $by, after: $this->describe($app));

            return $app;
        });
    }

    /** @param  array<string, mixed>  $data */
    public function update(PartnerApp $app, array $data, User $by): PartnerApp
    {
        return DB::transaction(function () use ($app, $data, $by): PartnerApp {
            $before = $this->describe($app);
            $changes = array_intersect_key($data, array_flip(['name', 'description', 'platform_wide', 'active']));

            if (array_key_exists('scopes', $data)) {
                $changes['scopes'] = array_values(array_unique((array) $data['scopes']));
            }

            $app->forceFill($changes)->save();

            if (array_key_exists('restaurant_ids', $data)) {
                $this->setRestaurants($app, (array) $data['restaurant_ids']);
            }

            // A scope or a restaurant taken away stops what is already
            // queued for it too, not only what comes next (review of PR #60).
            self::setAsideNoLongerAllowed($app);

            $this->audit->record('partner.app.updated', $app, $by, before: $before, after: $this->describe($app));

            return $app;
        });
    }

    /**
     * A new key. The answer's `key` is the only time it is ever shown.
     *
     * @return array{model: PartnerApiKey, key: string}
     */
    public function issueKey(PartnerApp $app, string $name, User $by, ?\DateTimeInterface $expiresAt = null, ?int $posConnectionId = null): array
    {
        $prefix = Str::lower(Str::random(12));
        $secret = Str::random(40);
        $plain = "tlp_{$prefix}_{$secret}";

        $key = PartnerApiKey::create([
            'partner_app_id' => $app->id,
            'name' => $name,
            'prefix' => $prefix,
            'key_hash' => hash('sha256', $plain),
            'last_four' => substr($secret, -4),
            'expires_at' => $expiresAt,
            // A key for one POS location only (docs/integrations/pos-api.md).
            'pos_connection_id' => $posConnectionId,
            'created_by' => $by->id,
        ]);

        $this->audit->record('partner.key.issued', $app, $by, after: ['key' => $key->public_id, 'name' => $name, 'prefix' => $prefix]);

        return ['model' => $key, 'key' => $plain];
    }

    /**
     * Replace a key: a new one now, the old one stops working - at once, or
     * after `$graceHours` so the partner can switch without an outage.
     *
     * @return array{model: PartnerApiKey, key: string}
     */
    public function rotateKey(PartnerApiKey $old, User $by, int $graceHours = 0): array
    {
        // A key that no longer works is replaced, never brought back for a
        // grace period (review of PR #48).
        if (! $old->isUsable()) {
            $graceHours = 0;
        }

        return DB::transaction(function () use ($old, $by, $graceHours): array {
            $app = PartnerApp::query()->findOrFail($old->partner_app_id);
            // The new key keeps a planned expiry, not one already past.
            $new = $this->issueKey($app, $old->name, $by, $old->expires_at?->isFuture() ? $old->expires_at : null, $old->getAttribute('pos_connection_id') === null ? null : (int) $old->getAttribute('pos_connection_id'));

            // The grace period can shorten the old key's life, never lengthen it.
            $graceEnds = now()->addHours($graceHours);
            $old->forceFill($graceHours > 0
                ? ['expires_at' => $old->expires_at !== null && $old->expires_at->lt($graceEnds) ? $old->expires_at : $graceEnds]
                : ['revoked_at' => $old->revoked_at ?? now()])->save();

            $this->audit->record('partner.key.rotated', $app, $by, after: ['old' => $old->public_id, 'new' => $new['model']->public_id, 'grace_hours' => $graceHours]);

            return $new;
        });
    }

    public function revokeKey(PartnerApiKey $key, User $by): void
    {
        if ($key->revoked_at !== null) {
            return;
        }

        $key->forceFill(['revoked_at' => now()])->save();
        $this->audit->record('partner.key.revoked', PartnerApp::query()->find($key->partner_app_id), $by, after: ['key' => $key->public_id]);
    }

    /**
     * A new webhook endpoint. The answer's `secret` is the only time the
     * signing secret is shown.
     *
     * @param  list<string>  $eventTypes
     * @return array{model: PartnerWebhookEndpoint, secret: string}
     */
    public function addEndpoint(PartnerApp $app, string $url, array $eventTypes, User $by): array
    {
        self::assertScopesAllow($app, $eventTypes);
        $this->urls->assertAcceptable($url);
        $secret = 'whsec_'.Str::random(40);

        $endpoint = PartnerWebhookEndpoint::create([
            'partner_app_id' => $app->id,
            'url' => $url,
            'event_types' => array_values(array_unique($eventTypes)),
            'secret' => $secret,
            'active' => true,
        ]);

        $this->audit->record('partner.endpoint.created', $app, $by, after: ['endpoint' => $endpoint->public_id, 'url' => $url, 'event_types' => $endpoint->event_types]);

        return ['model' => $endpoint, 'secret' => $secret];
    }

    /**
     * The endpoint of a POS connection (docs/integrations/pos-api.md). Its
     * event types are the POS events, which the app's partner scopes do not
     * govern; the address is checked like any other. The secret is shown in
     * this answer only.
     *
     * @param  list<string>  $eventTypes
     * @return array{model: PartnerWebhookEndpoint, secret: string}
     */
    public function addDedicatedEndpoint(PartnerApp $app, int $posConnectionId, string $url, array $eventTypes, User $by): array
    {
        $this->urls->assertAcceptable($url);
        $secret = 'whsec_'.Str::random(40);

        $endpoint = PartnerWebhookEndpoint::create([
            'partner_app_id' => $app->id,
            'pos_connection_id' => $posConnectionId,
            'url' => $url,
            'event_types' => array_values(array_unique($eventTypes)),
            'secret' => $secret,
            'active' => true,
        ]);

        $this->audit->record('partner.endpoint.created', $app, $by, after: ['endpoint' => $endpoint->public_id, 'url' => $url, 'event_types' => $endpoint->event_types, 'pos_connection' => $posConnectionId]);

        return ['model' => $endpoint, 'secret' => $secret];
    }

    /**
     * Change a POS connection's endpoint: its address, its events, on or
     * off. Switching it back on clears the failures that switched it off.
     *
     * @param  array{url?: string, event_types?: list<string>, active?: bool}  $data
     */
    public function updateDedicatedEndpoint(PartnerWebhookEndpoint $endpoint, array $data, User $by): PartnerWebhookEndpoint
    {
        $before = ['url' => $endpoint->url, 'event_types' => $endpoint->event_types, 'active' => $endpoint->active];

        if (isset($data['url']) && $data['url'] !== $endpoint->url) {
            $this->urls->assertAcceptable($data['url']);
            $endpoint->url = $data['url'];
        }

        if (isset($data['event_types'])) {
            $endpoint->event_types = array_values(array_unique($data['event_types']));
        }

        if (array_key_exists('active', $data)) {
            $endpoint->active = (bool) $data['active'];
        }

        // Saving it again is how a restaurant switches a failing address back on.
        if ($endpoint->active) {
            $endpoint->forceFill(['disabled_at' => null, 'disabled_reason' => null, 'consecutive_failures' => 0]);
        }

        $endpoint->save();

        $this->audit->record('partner.endpoint.updated', PartnerApp::query()->find($endpoint->partner_app_id), $by, before: $before,
            after: ['url' => $endpoint->url, 'event_types' => $endpoint->event_types, 'active' => $endpoint->active]);

        return $endpoint;
    }

    /**
     * Change an endpoint. Switching it back on clears the failures that
     * switched it off.
     *
     * @param  array{url?: string, event_types?: list<string>, active?: bool}  $data
     */
    public function updateEndpoint(PartnerWebhookEndpoint $endpoint, array $data, User $by): PartnerWebhookEndpoint
    {
        $before = ['url' => $endpoint->url, 'event_types' => $endpoint->event_types, 'active' => $endpoint->active];

        if (isset($data['url'])) {
            $this->urls->assertAcceptable($data['url']);
            $endpoint->url = $data['url'];
        }

        if (isset($data['event_types'])) {
            self::assertScopesAllow(PartnerApp::query()->findOrFail($endpoint->partner_app_id), $data['event_types']);
            $endpoint->event_types = array_values(array_unique($data['event_types']));
        }

        if (array_key_exists('active', $data)) {
            $endpoint->active = (bool) $data['active'];

            if ($endpoint->active) {
                $endpoint->forceFill(['disabled_at' => null, 'disabled_reason' => null, 'consecutive_failures' => 0]);
            }
        }

        $endpoint->save();

        $this->audit->record('partner.endpoint.updated', PartnerApp::query()->find($endpoint->partner_app_id), $by, before: $before,
            after: ['url' => $endpoint->url, 'event_types' => $endpoint->event_types, 'active' => $endpoint->active]);

        return $endpoint;
    }

    /** @return array{model: PartnerWebhookEndpoint, secret: string} */
    public function rotateSecret(PartnerWebhookEndpoint $endpoint, User $by): array
    {
        $secret = 'whsec_'.Str::random(40);
        $endpoint->forceFill(['secret' => $secret])->save();
        $this->audit->record('partner.endpoint.secret_rotated', PartnerApp::query()->find($endpoint->partner_app_id), $by, after: ['endpoint' => $endpoint->public_id]);

        return ['model' => $endpoint, 'secret' => $secret];
    }

    public function removeEndpoint(PartnerWebhookEndpoint $endpoint, User $by): void
    {
        $this->audit->record('partner.endpoint.removed', PartnerApp::query()->find($endpoint->partner_app_id), $by, before: ['endpoint' => $endpoint->public_id, 'url' => $endpoint->url]);
        $endpoint->delete();
    }

    /**
     * Send one logged event again, now - unless its app may no longer
     * receive it (review of PR #60).
     */
    public function redeliver(PartnerWebhookDelivery $delivery, User $by): PartnerWebhookDelivery
    {
        $endpoint = PartnerWebhookEndpoint::query()->with('app')->find($delivery->partner_webhook_endpoint_id);
        $refusal = $endpoint === null ? null : self::refusalFor($endpoint, $delivery, app()->bound(DedicatedEndpoints::class) ? app(DedicatedEndpoints::class) : null);

        if ($refusal !== null) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['delivery' => [$refusal]]);
        }

        $delivery->forceFill([
            'status' => PartnerWebhookDelivery::PENDING,
            'attempts' => 0,
            'next_attempt_at' => now(),
        ])->save();

        $this->audit->record('partner.delivery.redelivered', null, $by, after: ['delivery' => $delivery->public_id]);

        return $delivery;
    }

    /**
     * An endpoint may only ask for events its app's scopes cover: order,
     * delivery and payment events need orders:read.
     *
     * @param  array<int, string>  $eventTypes
     */
    private static function assertScopesAllow(PartnerApp $app, array $eventTypes): void
    {
        foreach ($eventTypes as $type) {
            if (! PartnerScopes::allowsEvent((array) $app->scopes, (string) $type)) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'event_types' => [__('This partner may not read orders, so it cannot receive order events. Give it the orders:read scope first.')],
                ]);
            }
        }
    }

    /**
     * Why a delivery may no longer be sent to its endpoint: for a POS
     * connection's endpoint the connection decides (DedicatedEndpoints);
     * otherwise the app's scopes and restaurants (refusal below).
     */
    public static function refusalFor(PartnerWebhookEndpoint $endpoint, PartnerWebhookDelivery $delivery, ?DedicatedEndpoints $dedicated): ?string
    {
        if ($endpoint->getAttribute('pos_connection_id') !== null) {
            return $dedicated?->refusal($endpoint, $delivery)
                ?? ($dedicated === null ? __('Not sent: this endpoint belongs to a POS connection that cannot be checked.') : null);
        }

        $app = $endpoint->relationLoaded('app') ? $endpoint->getRelationValue('app') : PartnerApp::query()->find($endpoint->partner_app_id);

        return $app instanceof PartnerApp ? self::refusal($app, $delivery->event_type, $delivery->restaurant_id) : null;
    }

    /**
     * Why an app may no longer receive an event - the scope it needs, or the
     * restaurant it is about, was taken away - or null when it may. Checked
     * when events are fanned out, again before every try (WebhookSender),
     * and when an administrator sends one again.
     */
    public static function refusal(PartnerApp $app, string $eventType, ?int $restaurantId): ?string
    {
        if (! PartnerScopes::allowsEvent((array) $app->scopes, $eventType)) {
            return self::noScope();
        }

        if (! $app->platform_wide && ($restaurantId === null || ! in_array($restaurantId, self::restaurantIdsOf($app), true))) {
            return self::noRestaurant();
        }

        return null;
    }

    /**
     * Sets aside, as dead and with why, the app's queued and retrying
     * deliveries it may no longer receive (review of PR #60): so they are
     * not sent, and not tried again for hours.
     *
     * @return int deliveries set aside
     */
    public static function setAsideNoLongerAllowed(PartnerApp $app): int
    {
        $queued = fn () => PartnerWebhookDelivery::query()
            ->whereIn('status', [PartnerWebhookDelivery::PENDING, PartnerWebhookDelivery::FAILED])
            // A POS connection's endpoint follows its connection, not these rules.
            ->whereIn('partner_webhook_endpoint_id', PartnerWebhookEndpoint::query()->where('partner_app_id', $app->id)->whereNull('pos_connection_id')->select('id'));
        $dead = fn (string $why): array => [
            'status' => PartnerWebhookDelivery::DEAD,
            'next_attempt_at' => null,
            'last_error' => $why,
            'updated_at' => now(),
        ];

        $allowed = array_values(array_filter(PartnerScopes::EVENT_TYPES, fn (string $type): bool => PartnerScopes::allowsEvent((array) $app->scopes, $type)));
        $count = $queued()->whereNotIn('event_type', $allowed)->update($dead(self::noScope()));

        if (! $app->platform_wide) {
            $restaurants = self::restaurantIdsOf($app);
            $count += $queued()
                ->when($restaurants !== [], fn ($q) => $q->where(fn ($q) => $q->whereNull('restaurant_id')->orWhereNotIn('restaurant_id', $restaurants)))
                ->update($dead(self::noRestaurant()));
        }

        return $count;
    }

    private static function noScope(): string
    {
        return __('Not sent: this partner app no longer has the scope this event needs.');
    }

    private static function noRestaurant(): string
    {
        return __('Not sent: this partner app no longer has access to this restaurant.');
    }

    /** @return list<array{id: string, name: string}> */
    public function restaurantsOf(PartnerApp $app): array
    {
        $ids = DB::table('partner_app_restaurants')->where('partner_app_id', $app->id)->pluck('restaurant_id');

        return Restaurant::query()->whereIn('id', $ids)->orderBy('name')->get(['id', 'public_id', 'name'])
            ->map(fn (Restaurant $r): array => ['id' => (string) $r->getAttribute('public_id'), 'name' => (string) $r->getAttribute('name')])
            ->values()->all();
    }

    /** @return list<int> restaurant ids the app may see; empty with platform_wide */
    public static function restaurantIdsOf(PartnerApp $app): array
    {
        return DB::table('partner_app_restaurants')->where('partner_app_id', $app->id)->pluck('restaurant_id')->map(fn ($id): int => (int) $id)->all();
    }

    /** @param  list<string>  $publicIds */
    private function setRestaurants(PartnerApp $app, array $publicIds): void
    {
        $ids = Restaurant::query()->whereIn('public_id', $publicIds)->pluck('id')->map(fn ($id): int => (int) $id)->all();

        if (count($ids) !== count(array_unique($publicIds))) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['restaurant_ids' => [__('One of these restaurants does not exist.')]]);
        }

        // A POS provider reaches restaurants through their POS connections only.
        if ($ids === [] && ! $app->platform_wide && ! in_array(PartnerScopes::POS, (array) $app->scopes, true)) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['restaurant_ids' => [__('Choose the restaurants this partner may see, or make it platform-wide.')]]);
        }

        DB::table('partner_app_restaurants')->where('partner_app_id', $app->id)->delete();
        DB::table('partner_app_restaurants')->insert(array_map(fn (int $id): array => [
            'partner_app_id' => $app->id,
            'restaurant_id' => $id,
            'created_at' => now(),
            'updated_at' => now(),
        ], $ids));
    }

    /** @return array<string, mixed> */
    private function describe(PartnerApp $app): array
    {
        return [
            'name' => $app->name,
            'scopes' => $app->scopes,
            'platform_wide' => $app->platform_wide,
            'active' => $app->active,
            'restaurants' => self::restaurantIdsOf($app),
        ];
    }
}
