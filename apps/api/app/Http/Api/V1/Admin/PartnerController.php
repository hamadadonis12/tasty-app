<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Partners\PartnerApps;
use App\Application\Partners\PartnerScopes;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\PartnerApiKey;
use App\Models\PartnerApp;
use App\Models\PartnerWebhookDelivery;
use App\Models\PartnerWebhookEndpoint;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Partner apps, API keys and webhooks for administrators (tracker G-126).
 *
 * A key and a webhook signing secret are in the answer once - when created
 * or rotated - and never again: only a hash of the key is kept, and the
 * secret is stored encrypted. Every change is in the audit trail.
 */
final class PartnerController extends Controller
{
    use RequiresPermission;

    public function __construct(private readonly PartnerApps $apps) {}

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);

        return ApiResponse::data([
            // Keys and endpoints of POS connections are on the Integrations page.
            'apps' => PartnerApp::query()->with([
                'keys' => fn ($q) => $q->whereNull('pos_connection_id'),
                'endpoints' => fn ($q) => $q->whereNull('pos_connection_id'),
            ])->orderBy('name')->get()
                ->map(fn (PartnerApp $app): array => $this->app($app))->values()->all(),
            'scopes' => PartnerScopes::ALL,
            'event_types' => PartnerScopes::EVENT_TYPES,
            // Off: endpoints can be set up, and nothing is sent yet.
            'webhooks_enabled' => (bool) config('partners.webhooks.enabled'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', Rule::in(PartnerScopes::ALL)],
            'platform_wide' => ['sometimes', 'boolean'],
            'restaurant_ids' => ['nullable', 'array', 'max:500'],
            'restaurant_ids.*' => ['uuid'],
            'active' => ['sometimes', 'boolean'],
        ]);

        $app = $this->apps->create($validated, $request->user());

        return ApiResponse::data($this->app($app->load(['keys', 'endpoints'])), status: 201);
    }

    public function update(Request $request, string $app): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);

        $validated = $request->validate([
            'name' => ['sometimes', 'string', 'max:120'],
            'description' => ['nullable', 'string', 'max:500'],
            'scopes' => ['sometimes', 'array', 'min:1'],
            'scopes.*' => ['string', Rule::in(PartnerScopes::ALL)],
            'platform_wide' => ['sometimes', 'boolean'],
            'restaurant_ids' => ['sometimes', 'array', 'max:500'],
            'restaurant_ids.*' => ['uuid'],
            'active' => ['sometimes', 'boolean'],
        ]);

        $model = $this->apps->update($this->findApp($app), $validated, $request->user());

        return ApiResponse::data($this->app($model->load(['keys', 'endpoints'])));
    }

    /** A new API key. `key` is shown in this answer only. */
    public function issueKey(Request $request, string $app): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);

        $issued = $this->apps->issueKey(
            $this->findApp($app),
            $validated['name'],
            $request->user(),
            isset($validated['expires_at']) ? Carbon::parse((string) $validated['expires_at']) : null,
        );

        // Never kept for an idempotent replay: shown once, here.
        $request->attributes->set('idempotency_redact', ['data.key']);

        return ApiResponse::data(self::key($issued['model']) + ['key' => $issued['key']], status: 201);
    }

    /** A new key in place of this one; the old one stops now or after `grace_hours`. */
    public function rotateKey(Request $request, string $app, string $key): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);

        $validated = $request->validate(['grace_hours' => ['nullable', 'integer', 'min:0', 'max:168']]);
        $issued = $this->apps->rotateKey($this->findKey($app, $key), $request->user(), (int) ($validated['grace_hours'] ?? 0));

        // Never kept for an idempotent replay: shown once, here.
        $request->attributes->set('idempotency_redact', ['data.key']);

        return ApiResponse::data(self::key($issued['model']) + ['key' => $issued['key']], status: 201);
    }

    public function revokeKey(Request $request, string $app, string $key): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);

        $model = $this->findKey($app, $key);
        $this->apps->revokeKey($model, $request->user());

        return ApiResponse::data(self::key($model->fresh() ?? $model));
    }

    /** A new webhook endpoint. `secret` is shown in this answer only. */
    public function addEndpoint(Request $request, string $app): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);

        $validated = $request->validate([
            'url' => ['required', 'string', 'max:2048', 'url:https'],
            'event_types' => ['required', 'array', 'min:1'],
            'event_types.*' => ['string', Rule::in(PartnerScopes::EVENT_TYPES)],
        ]);

        $added = $this->apps->addEndpoint($this->findApp($app), $validated['url'], array_values($validated['event_types']), $request->user());

        $request->attributes->set('idempotency_redact', ['data.secret']);

        return ApiResponse::data(self::endpoint($added['model']) + ['secret' => $added['secret']], status: 201);
    }

    public function updateEndpoint(Request $request, string $app, string $endpoint): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);

        $validated = $request->validate([
            'url' => ['sometimes', 'string', 'max:2048', 'url:https'],
            'event_types' => ['sometimes', 'array', 'min:1'],
            'event_types.*' => ['string', Rule::in(PartnerScopes::EVENT_TYPES)],
            'active' => ['sometimes', 'boolean'],
        ]);

        $model = $this->apps->updateEndpoint($this->findEndpoint($app, $endpoint), $validated, $request->user());

        return ApiResponse::data(self::endpoint($model));
    }

    public function rotateSecret(Request $request, string $app, string $endpoint): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);

        $rotated = $this->apps->rotateSecret($this->findEndpoint($app, $endpoint), $request->user());

        $request->attributes->set('idempotency_redact', ['data.secret']);

        return ApiResponse::data(self::endpoint($rotated['model']) + ['secret' => $rotated['secret']]);
    }

    public function removeEndpoint(Request $request, string $app, string $endpoint): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);

        $this->apps->removeEndpoint($this->findEndpoint($app, $endpoint), $request->user());

        return ApiResponse::data(['removed' => true]);
    }

    /** What was sent to an endpoint, newest first, with each answer. */
    public function deliveries(Request $request, string $app, string $endpoint): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in([PartnerWebhookDelivery::PENDING, PartnerWebhookDelivery::SUCCEEDED, PartnerWebhookDelivery::FAILED, PartnerWebhookDelivery::DEAD])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $model = $this->findEndpoint($app, $endpoint);

        $page = PartnerWebhookDelivery::query()
            ->where('partner_webhook_endpoint_id', $model->id)
            ->when(isset($validated['status']), fn ($q) => $q->where('status', $validated['status']))
            ->orderByDesc('id')
            ->paginate(min((int) ($validated['per_page'] ?? 25), 100));

        $page->setCollection($page->getCollection()->map(fn (PartnerWebhookDelivery $d): array => self::delivery($d)));

        return ApiResponse::paginated($page);
    }

    /** Send a logged event again, now. */
    public function redeliver(Request $request, string $delivery): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);

        $model = PartnerWebhookDelivery::query()->where('public_id', $delivery)->first()
            ?? throw DomainException::of(ErrorCode::NotFound);

        return ApiResponse::data(self::delivery($this->apps->redeliver($model, $request->user())));
    }

    private function findApp(string $publicId): PartnerApp
    {
        return PartnerApp::query()->where('public_id', $publicId)->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }

    private function findKey(string $app, string $key): PartnerApiKey
    {
        return PartnerApiKey::query()->where('public_id', $key)->where('partner_app_id', $this->findApp($app)->id)->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }

    private function findEndpoint(string $app, string $endpoint): PartnerWebhookEndpoint
    {
        return PartnerWebhookEndpoint::query()->where('public_id', $endpoint)->where('partner_app_id', $this->findApp($app)->id)->first()
            ?? throw DomainException::of(ErrorCode::NotFound);
    }

    /** @return array<string, mixed> */
    private function app(PartnerApp $app): array
    {
        return [
            'id' => $app->public_id,
            'name' => $app->name,
            'description' => $app->description,
            'scopes' => (array) $app->scopes,
            'platform_wide' => $app->platform_wide,
            'active' => $app->active,
            'restaurants' => $this->apps->restaurantsOf($app),
            'keys' => $app->keys->sortByDesc('id')->map(fn (PartnerApiKey $k): array => self::key($k))->values()->all(),
            'webhooks' => $app->endpoints->sortBy('id')->map(fn (PartnerWebhookEndpoint $e): array => self::endpoint($e))->values()->all(),
            'created_at' => $app->created_at?->toIso8601String(),
        ];
    }

    /** @return array{id: string, name: string, prefix: string, last_four: string, active: bool, last_used_at: ?string, expires_at: ?string, revoked_at: ?string, created_at: ?string} */
    private static function key(PartnerApiKey $key): array
    {
        return [
            'id' => $key->public_id,
            'name' => $key->name,
            // Enough to recognise a key, not to use it.
            'prefix' => 'tlp_'.$key->prefix,
            'last_four' => $key->last_four,
            'active' => $key->isUsable(),
            'last_used_at' => $key->last_used_at?->toIso8601String(),
            'expires_at' => $key->expires_at?->toIso8601String(),
            'revoked_at' => $key->revoked_at?->toIso8601String(),
            'created_at' => $key->created_at?->toIso8601String(),
        ];
    }

    /** @return array{id: string, url: string, event_types: list<string>, active: bool, consecutive_failures: int, disabled_at: ?string, disabled_reason: ?string, last_success_at: ?string, last_failure_at: ?string} */
    private static function endpoint(PartnerWebhookEndpoint $endpoint): array
    {
        return [
            'id' => $endpoint->public_id,
            'url' => $endpoint->url,
            'event_types' => (array) $endpoint->event_types,
            'active' => $endpoint->active && $endpoint->disabled_at === null,
            'consecutive_failures' => $endpoint->consecutive_failures,
            'disabled_at' => $endpoint->disabled_at?->toIso8601String(),
            'disabled_reason' => $endpoint->disabled_reason,
            'last_success_at' => $endpoint->last_success_at?->toIso8601String(),
            'last_failure_at' => $endpoint->last_failure_at?->toIso8601String(),
        ];
    }

    /** @return array{id: string, event_id: string, event_type: string, status: string, attempts: int, next_attempt_at: ?string, last_status_code: ?int, last_error: ?string, last_duration_ms: ?int, delivered_at: ?string, created_at: ?string} */
    private static function delivery(PartnerWebhookDelivery $delivery): array
    {
        return [
            'id' => $delivery->public_id,
            'event_id' => $delivery->event_id,
            'event_type' => $delivery->event_type,
            'status' => $delivery->status,
            'attempts' => $delivery->attempts,
            'next_attempt_at' => $delivery->next_attempt_at?->toIso8601String(),
            'last_status_code' => $delivery->last_status_code,
            'last_error' => $delivery->last_error,
            'last_duration_ms' => $delivery->last_duration_ms,
            'delivered_at' => $delivery->delivered_at?->toIso8601String(),
            'created_at' => $delivery->created_at?->toIso8601String(),
        ];
    }
}
