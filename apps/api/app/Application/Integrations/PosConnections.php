<?php

declare(strict_types=1);

namespace App\Application\Integrations;

use App\Application\Audit\AuditLogger;
use App\Application\Partners\PartnerApps;
use App\Application\Partners\PartnerScopes;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\MenuItem;
use App\Models\PartnerApiKey;
use App\Models\PartnerApp;
use App\Models\PartnerWebhookDelivery;
use App\Models\PartnerWebhookEndpoint;
use App\Models\PosConnection;
use App\Models\PosOrder;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * POS connections as administrators and restaurants manage them
 * (docs/integrations/pos-api.md, "Connecting a location").
 *
 * An administrator creates the connection - which branch, which POS
 * provider (a partner app with the pos:integrate scope), production or
 * sandbox. The restaurant then switches it on in its portal, makes the API
 * key it gives the POS, and enters the POS's webhook address. Keys and
 * signing secrets are shown once; every change is in the audit trail.
 */
final class PosConnections
{
    public function __construct(
        private readonly PartnerApps $partners,
        private readonly PosWebhooks $webhooks,
        private readonly AuditLogger $audit,
        private readonly StoreControls $store,
    ) {}

    public function create(PartnerApp $provider, Branch $branch, string $environment, User $by): PosConnection
    {
        if (! in_array(PartnerScopes::POS, (array) $provider->scopes, true) || ! $provider->active) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'provider_id' => [__('This partner app is not a POS provider: give it the pos:integrate scope, and switch it on.')],
            ]);
        }

        try {
            // In a savepoint: a refused insert must not spoil the caller's transaction.
            $connection = DB::transaction(fn (): PosConnection => PosConnection::create([
                'partner_app_id' => $provider->id,
                'restaurant_id' => (int) $branch->restaurant_id,
                'branch_id' => $branch->id,
                'environment' => $environment,
                // A sandbox location needs no restaurant's consent: it never touches real orders.
                'status' => $environment === PosConnection::SANDBOX ? PosConnection::ACTIVE : PosConnection::PENDING,
                'enabled_at' => $environment === PosConnection::SANDBOX ? now() : null,
                'created_by' => $by->id,
            ]));
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505') {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'branch_id' => [__('This branch already has a POS connection here. Remove it first.')],
                ]);
            }

            throw $e;
        }

        $this->audit->record('pos.connection.created', $branch, $by, after: [
            'connection' => $connection->public_id, 'provider' => $provider->public_id, 'environment' => $environment,
        ]);

        return $connection;
    }

    public function enable(PosConnection $connection, User $by, ?bool $autoAccept = null): PosConnection
    {
        $this->assertNotRemoved($connection);

        $branch = Branch::query()->with('restaurant')->find($connection->branch_id);

        $connection->forceFill([
            'status' => PosConnection::ACTIVE,
            // The store's state now: the POS reads it with GET .../store, and
            // store.status_changed is sent from the next change on.
            'last_store_status' => $branch === null || $connection->isSandbox() ? $connection->last_store_status : $this->store->state($branch)['status'],
            'last_store_status_at' => now(),
            'enabled_at' => now(),
            'enabled_by' => $by->id,
            'disabled_at' => null,
            'disabled_by' => null,
            'disabled_reason' => null,
        ] + ($autoAccept === null ? [] : ['auto_accept' => $autoAccept]))->save();

        $this->audit->record('pos.connection.enabled', $this->branchOf($connection), $by, after: ['connection' => $connection->public_id]);

        return $connection;
    }

    public function setAutoAccept(PosConnection $connection, bool $autoAccept, User $by): PosConnection
    {
        $this->assertNotRemoved($connection);
        $connection->forceFill(['auto_accept' => $autoAccept])->save();
        $this->audit->record('pos.connection.updated', $this->branchOf($connection), $by, after: ['connection' => $connection->public_id, 'auto_accept' => $autoAccept]);

        return $connection;
    }

    public function disable(PosConnection $connection, User $by, ?string $reason = null): PosConnection
    {
        $this->assertNotRemoved($connection);

        $connection->forceFill([
            'status' => PosConnection::DISABLED,
            'disabled_at' => now(),
            'disabled_by' => $by->id,
            'disabled_reason' => $reason,
        ])->save();

        $this->audit->record('pos.connection.disabled', $this->branchOf($connection), $by, $reason, after: ['connection' => $connection->public_id]);

        return $connection;
    }

    /**
     * Removed for good: its keys stop at once, its address gets nothing more
     * (queued events are set aside by the sender), and the branch may be
     * connected again.
     */
    public function remove(PosConnection $connection, User $by): void
    {
        if ($connection->removed_at !== null) {
            return;
        }

        DB::transaction(function () use ($connection, $by): void {
            PartnerApiKey::query()->where('pos_connection_id', $connection->id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'updated_at' => now()]);
            PartnerWebhookEndpoint::query()->where('pos_connection_id', $connection->id)->update(['active' => false, 'updated_at' => now()]);

            $connection->forceFill([
                'status' => PosConnection::DISABLED,
                'removed_at' => now(),
                'disabled_at' => $connection->disabled_at ?? now(),
                'disabled_by' => $by->id,
            ])->save();

            $this->audit->record('pos.connection.removed', $this->branchOf($connection), $by, after: ['connection' => $connection->public_id]);
        });
    }

    /** @return array{model: PartnerApiKey, key: string} */
    public function issueKey(PosConnection $connection, string $name, User $by): array
    {
        $this->assertNotRemoved($connection);

        return $this->partners->issueKey($this->provider($connection), $name, $by, null, $connection->id);
    }

    /** @return array{model: PartnerApiKey, key: string} */
    public function rotateKey(PosConnection $connection, string $keyId, User $by, int $graceHours = 0): array
    {
        $this->assertNotRemoved($connection);

        return $this->partners->rotateKey($this->key($connection, $keyId), $by, $graceHours);
    }

    public function revokeKey(PosConnection $connection, string $keyId, User $by): PartnerApiKey
    {
        $key = $this->key($connection, $keyId);
        $this->partners->revokeKey($key, $by);

        return $key->fresh() ?? $key;
    }

    /**
     * The POS's webhook address and the events it wants. The first time, the
     * answer carries the signing secret, shown once; later saves keep it.
     * Saving switches an address that failed too often back on.
     *
     * @param  list<string>  $eventTypes
     * @return array{model: PartnerWebhookEndpoint, secret: ?string}
     */
    public function setWebhook(PosConnection $connection, string $url, array $eventTypes, User $by): array
    {
        $this->assertNotRemoved($connection);
        $eventTypes = array_values(array_intersect(PosPayloads::EVENT_TYPES, $eventTypes));

        $endpoint = $connection->partner_webhook_endpoint_id === null ? null : PartnerWebhookEndpoint::query()->find($connection->partner_webhook_endpoint_id);

        if ($endpoint !== null) {
            return ['model' => $this->partners->updateDedicatedEndpoint($endpoint, ['url' => $url, 'event_types' => $eventTypes, 'active' => true], $by), 'secret' => null];
        }

        return DB::transaction(function () use ($connection, $url, $eventTypes, $by): array {
            $made = $this->partners->addDedicatedEndpoint($this->provider($connection), $connection->id, $url, $eventTypes, $by);
            $connection->forceFill(['partner_webhook_endpoint_id' => $made['model']->id])->save();

            return $made;
        });
    }

    /** @return array{model: PartnerWebhookEndpoint, secret: string} */
    public function rotateSecret(PosConnection $connection, User $by): array
    {
        return $this->partners->rotateSecret($this->endpoint($connection), $by);
    }

    /** A sample event to the POS's address, to check it is reachable and checks signatures. */
    public function sendTest(PosConnection $connection, User $by): PartnerWebhookDelivery
    {
        $this->assertNotRemoved($connection);
        $this->endpoint($connection);

        $delivery = $this->webhooks->queue($connection, PosPayloads::TEST, [
            'message' => 'This is a test event from TastyLife. Answer 2xx to confirm your endpoint works.',
            'sent_by' => 'tastylife',
        ], 'test', evenIfOff: true);

        if ($delivery === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['webhook' => [__('Enter the POS webhook address first.')]]);
        }

        $this->audit->record('pos.connection.tested', $this->branchOf($connection), $by, after: ['connection' => $connection->public_id]);

        return $delivery;
    }

    /**
     * A made-up order for a sandbox location, sent as order.created, so a POS
     * developer can accept, refuse and move it through the POS API. It is not
     * a TastyLife order: no kitchen, customer or driver ever sees it. Made by
     * TastyLife staff in the admin console, or ($by null) by the POS itself
     * with its sandbox key (POST /pos/locations/{location}/sandbox/orders).
     */
    public function simulateOrder(PosConnection $connection, ?User $by, string $fulfilment = 'delivery'): PosOrder
    {
        if (! $connection->isSandbox()) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['connection' => [__('Orders can only be simulated on a sandbox location.')]]);
        }

        $this->assertNotRemoved($connection);
        $id = (string) Str::uuid();
        $payload = $this->sampleOrder($connection, $id, $fulfilment);

        $link = PosOrder::create([
            'pos_connection_id' => $connection->id,
            'sandbox_id' => $id,
            'sandbox_payload' => $payload,
            'sandbox_status' => 'placed',
            'sent_at' => now(),
        ]);

        $delivery = $this->webhooks->queue($connection, PosPayloads::ORDER_CREATED, ['order' => $payload], $id);
        $link->forceFill(['created_event_id' => $delivery?->event_id])->save();

        $this->audit->record('pos.sandbox.order_simulated', $this->branchOf($connection), $by, after: ['connection' => $connection->public_id, 'order' => $id]);

        return $link;
    }

    /** @return array<string, mixed> */
    private function sampleOrder(PosConnection $connection, string $id, string $fulfilment): array
    {
        $branch = $this->branchOf($connection);
        $items = MenuItem::query()
            ->whereHas('category', fn ($q) => $q->where('restaurant_id', $connection->restaurant_id))
            ->with('modifierGroups.modifiers')
            ->orderBy('id')->limit(2)->get();

        $lines = $items->isEmpty()
            ? [['id' => (string) Str::uuid(), 'menu_item_id' => null, 'plu' => 'SANDBOX-1', 'name' => 'Sandbox burger', 'quantity' => 2,
                'unit_price_centimes' => 850000, 'line_total_centimes' => 1700000, 'notes' => 'No onions', 'options' => [], 'components' => []]]
            : $items->values()->map(function (MenuItem $item, int $i): array {
                $option = $item->modifierGroups->first()?->modifiers->first();
                $unit = (int) $item->price_centimes + ($option === null ? 0 : (int) $option->price_delta_centimes);
                $quantity = $i === 0 ? 2 : 1;

                return [
                    'id' => (string) Str::uuid(),
                    'menu_item_id' => $item->public_id,
                    'plu' => $item->getAttribute('external_id'),
                    'name' => (string) $item->name,
                    'quantity' => $quantity,
                    'unit_price_centimes' => $unit,
                    'line_total_centimes' => $unit * $quantity,
                    'notes' => $i === 0 ? 'No onions' : null,
                    'options' => $option === null ? [] : [[
                        'option_id' => $option->public_id, 'plu' => $option->getAttribute('external_id'),
                        'name' => (string) $option->name, 'price_delta_centimes' => (int) $option->price_delta_centimes,
                    ]],
                    'components' => [],
                ];
            })->all();

        $subtotal = array_sum(array_column($lines, 'line_total_centimes'));
        $fee = $fulfilment === 'pickup' ? 0 : 200000;

        return [
            'id' => $id,
            'reference' => 'TL-SBX'.strtoupper(Str::random(4)),
            'status' => 'placed',
            'fulfilment' => $fulfilment,
            'placed_at' => now()->toIso8601String(),
            'scheduled_for' => null,
            'accepted_at' => null,
            'ready_at' => null,
            'delivered_at' => null,
            'cancelled_at' => null,
            'estimated_ready_at' => null,
            'pos_order_id' => null,
            'customer' => ['first_name' => 'Sandbox'],
            'items' => $lines,
            'currency' => (string) ($branch->getAttribute('currency') ?? 'CDF'),
            'totals' => [
                'subtotal_centimes' => $subtotal, 'delivery_fee_centimes' => $fee, 'small_order_fee_centimes' => 0,
                'busy_fee_centimes' => 0, 'tax_centimes' => 0, 'tax_inclusive' => true, 'discount_centimes' => 0,
                'adjusted_centimes' => 0, 'total_centimes' => $subtotal + $fee, 'tip_centimes' => 0,
            ],
            'payment' => ['method' => 'cash', 'status' => 'cash_on_delivery', 'cash_to_collect_centimes' => $subtotal + $fee],
            'delivery' => $fulfilment === 'pickup' ? null : ['area' => 'Gombe'],
            'cancellation' => null,
            'sandbox' => true,
        ];
    }

    /**
     * The last deliveries to the connection's address, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function deliveries(PosConnection $connection, int $limit = 50): array
    {
        if ($connection->partner_webhook_endpoint_id === null) {
            return [];
        }

        return PartnerWebhookDelivery::query()
            ->where('partner_webhook_endpoint_id', $connection->partner_webhook_endpoint_id)
            ->orderByDesc('id')->limit(max(1, min(200, $limit)))->get()
            ->map(fn (PartnerWebhookDelivery $d): array => self::delivery($d))->values()->all();
    }

    public function resend(PosConnection $connection, string $deliveryId, User $by): PartnerWebhookDelivery
    {
        $delivery = PartnerWebhookDelivery::query()
            ->where('public_id', $deliveryId)
            ->where('partner_webhook_endpoint_id', $connection->partner_webhook_endpoint_id ?? 0)
            ->first() ?? throw DomainException::of(ErrorCode::NotFound);

        return $this->partners->redeliver($delivery, $by);
    }

    /**
     * Deliveries of the last 24 hours by result, and the share that failed.
     *
     * @return array{succeeded: int, failed: int, dead: int, pending: int, failure_rate: float, last_success_at: ?string, last_failure_at: ?string, address_switched_off: bool, disabled_reason: ?string}
     */
    public function health(PosConnection $connection): array
    {
        $endpoint = $connection->partner_webhook_endpoint_id === null ? null : PartnerWebhookEndpoint::query()->find($connection->partner_webhook_endpoint_id);
        $counts = $endpoint === null ? collect() : PartnerWebhookDelivery::query()
            ->where('partner_webhook_endpoint_id', $endpoint->id)
            ->where('created_at', '>=', now()->subDay())
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');

        $succeeded = (int) ($counts['succeeded'] ?? 0);
        $failed = (int) ($counts['failed'] ?? 0);
        $dead = (int) ($counts['dead'] ?? 0);
        $finished = $succeeded + $dead;
        $timing = $endpoint === null ? null : PartnerWebhookDelivery::query()
            ->where('partner_webhook_endpoint_id', $endpoint->id)->where('created_at', '>=', now()->subDay())->where('status', 'succeeded')
            ->selectRaw('avg(last_duration_ms) as ms, count(*) filter (where attempts > 1) as retried')->first();

        return [
            'succeeded' => $succeeded,
            'failed' => $failed,
            'dead' => $dead,
            'pending' => (int) ($counts['pending'] ?? 0),
            // Of the deliveries that finished, the share given up on.
            'failure_rate' => $finished === 0 ? 0.0 : round($dead / $finished, 4),
            // How long the till took to answer, and deliveries a retry saved.
            'average_ms' => $timing?->ms === null ? null : (int) round((float) $timing->ms),
            'retried_ok' => (int) ($timing->retried ?? 0),
            'last_success_at' => $endpoint?->last_success_at?->toIso8601String(),
            'last_failure_at' => $endpoint?->last_failure_at?->toIso8601String(),
            'address_switched_off' => $endpoint !== null && (! $endpoint->active || $endpoint->disabled_at !== null),
            'disabled_reason' => $endpoint?->disabled_reason,
        ];
    }

    /** @return array<string, mixed> */
    public function describe(PosConnection $connection, bool $withLog = false): array
    {
        $provider = PartnerApp::query()->find($connection->partner_app_id);
        $branch = Branch::withTrashed()->with('restaurant')->find($connection->branch_id);
        $endpoint = $connection->partner_webhook_endpoint_id === null ? null : PartnerWebhookEndpoint::query()->find($connection->partner_webhook_endpoint_id);

        return [
            'id' => $connection->public_id,
            // What the restaurant gives the POS, with the key.
            'location_id' => $connection->public_id,
            'environment' => $connection->environment,
            'status' => $connection->removed_at !== null ? 'removed' : $connection->status,
            'auto_accept' => $connection->auto_accept,
            'external_location_id' => $connection->external_location_id,
            'provider' => $provider === null ? null : ['id' => $provider->public_id, 'name' => $provider->name, 'active' => $provider->active],
            'branch' => $branch === null ? null : [
                'id' => $branch->public_id,
                'name' => (string) $branch->name,
                'restaurant' => (string) $branch->getRelationValue('restaurant')?->getAttribute('name'),
                'restaurant_id' => $branch->getRelationValue('restaurant')?->getAttribute('public_id'),
            ],
            'store_status' => $connection->last_store_status,
            'enabled_at' => $connection->enabled_at?->toIso8601String(),
            'disabled_at' => $connection->disabled_at?->toIso8601String(),
            'disabled_reason' => $connection->disabled_reason,
            'created_at' => $connection->getAttribute('created_at')?->toIso8601String(),
            'webhook' => $endpoint === null ? null : [
                'url' => $endpoint->url,
                'event_types' => $endpoint->event_types,
                'active' => $endpoint->active && $endpoint->disabled_at === null,
                'disabled_reason' => $endpoint->disabled_reason,
            ],
            'keys' => PartnerApiKey::query()->where('pos_connection_id', $connection->id)->orderByDesc('id')->get()
                ->map(fn (PartnerApiKey $key): array => [
                    'id' => $key->public_id,
                    'name' => $key->name,
                    'prefix' => $key->prefix,
                    'last_four' => $key->last_four,
                    'active' => $key->isUsable(),
                    'last_used_at' => $key->last_used_at?->toIso8601String(),
                    'expires_at' => $key->expires_at?->toIso8601String(),
                    'revoked_at' => $key->revoked_at?->toIso8601String(),
                ])->values()->all(),
            'health' => $this->health($connection),
        ] + ($withLog ? [
            'deliveries' => $this->deliveries($connection),
            'menu_imports' => $connection->menuImports()->orderByDesc('id')->limit(10)->get()
                ->map(fn ($import): array => PosMenuPush::describe($import, withDiff: false))->values()->all(),
        ] : []);
    }

    /** @return array<string, mixed> */
    public static function delivery(PartnerWebhookDelivery $d): array
    {
        return [
            'id' => $d->public_id,
            'event_id' => $d->event_id,
            'event_type' => $d->event_type,
            // The order it was about, for the log ("TL-8821").
            'order_reference' => data_get($d->payload, 'data.reference') ?? data_get($d->payload, 'data.order.reference'),
            'status' => $d->status,
            'attempts' => $d->attempts,
            'response_code' => $d->last_status_code,
            'error' => $d->last_error,
            'duration_ms' => $d->last_duration_ms,
            'next_attempt_at' => $d->next_attempt_at?->toIso8601String(),
            'delivered_at' => $d->delivered_at?->toIso8601String(),
            'created_at' => $d->getAttribute('created_at')?->toIso8601String(),
        ];
    }

    private function provider(PosConnection $connection): PartnerApp
    {
        return PartnerApp::query()->findOrFail($connection->partner_app_id);
    }

    private function branchOf(PosConnection $connection): Branch
    {
        return Branch::withTrashed()->findOrFail($connection->branch_id);
    }

    private function endpoint(PosConnection $connection): PartnerWebhookEndpoint
    {
        return ($connection->partner_webhook_endpoint_id === null ? null : PartnerWebhookEndpoint::query()->find($connection->partner_webhook_endpoint_id))
            ?? throw DomainException::of(ErrorCode::ValidationFailed, ['webhook' => [__('Enter the POS webhook address first.')]]);
    }

    private function key(PosConnection $connection, string $keyId): PartnerApiKey
    {
        return PartnerApiKey::query()->where('public_id', $keyId)->where('pos_connection_id', $connection->id)->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }

    private function assertNotRemoved(PosConnection $connection): void
    {
        if ($connection->removed_at !== null) {
            throw DomainException::of(ErrorCode::NotFound);
        }
    }
}
