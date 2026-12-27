<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Integrations\PosConnections;
use App\Application\Integrations\PosPayloads;
use App\Application\Integrations\PosSandbox;
use App\Application\Partners\PartnerApps;
use App\Application\Partners\PartnerScopes;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\PartnerApiKey;
use App\Models\PartnerApp;
use App\Models\PosConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * POS integrations in the admin console (docs/integrations/pos-api.md):
 * providers, connections per branch, their health and delivery logs, the
 * sandbox ("Create sandbox credentials", "Simulate order").
 *
 * Providers themselves are partner apps with the pos:integrate scope, made
 * on the Partners page. Needs admin.partner.manage, like that page.
 */
final class IntegrationController extends Controller
{
    use RequiresPermission;

    public function __construct(
        private readonly PosConnections $connections,
        private readonly PosSandbox $sandbox,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);

        $connections = PosConnection::query()->whereNull('removed_at')->orderByDesc('id')->limit(500)->get();
        $described = $connections->map(fn (PosConnection $c): array => $this->connections->describe($c))->values();

        $providers = PartnerApp::query()->whereJsonContains('scopes', PartnerScopes::POS)->orderBy('name')->get()
            ->map(function (PartnerApp $app) use ($described): array {
                $mine = $described->filter(fn (array $c): bool => ($c['provider']['id'] ?? null) === $app->public_id);
                $succeeded = $mine->sum(fn (array $c): int => $c['health']['succeeded']);
                $dead = $mine->sum(fn (array $c): int => $c['health']['dead']);

                return [
                    'id' => $app->public_id,
                    'name' => $app->name,
                    'active' => $app->active,
                    'connections' => $mine->count(),
                    'failure_rate' => $succeeded + $dead === 0 ? 0.0 : round($dead / ($succeeded + $dead), 4),
                ];
            })->values()->all();

        return ApiResponse::data([
            'providers' => $providers,
            'connections' => $described->all(),
            'event_types' => PosPayloads::EVENT_TYPES,
            // For the "connect a branch" picker.
            'branches' => Branch::query()->with('restaurant:id,name')->orderBy('restaurant_id')->orderBy('name')->limit(1000)->get()
                ->map(fn (Branch $b): array => ['id' => (string) $b->public_id, 'name' => (string) $b->name, 'restaurant' => (string) $b->getRelationValue('restaurant')?->getAttribute('name')])
                ->values()->all(),
            // Off: nothing reaches any POS (config/partners.php).
            'webhooks_enabled' => (bool) config('partners.webhooks.enabled'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);

        $validated = $request->validate([
            'provider_id' => ['required', 'uuid'],
            'branch_id' => ['required', 'uuid'],
            'environment' => ['required', Rule::in([PosConnection::PRODUCTION, PosConnection::SANDBOX])],
        ]);

        $connection = $this->connections->create(
            $this->provider((string) $validated['provider_id']),
            Branch::query()->where('public_id', $validated['branch_id'])->first() ?? throw DomainException::of(ErrorCode::ValidationFailed, ['branch_id' => [__('No such branch.')]]),
            (string) $validated['environment'],
            $request->user(),
        );

        return ApiResponse::data($this->connections->describe($connection), status: 201);
    }

    public function show(Request $request, string $connection): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);

        $model = $this->find($connection);
        // The restaurant's other tills, for the branch switch on the page.
        $restaurantId = Branch::withTrashed()->whereKey($model->branch_id)->value('restaurant_id');
        $siblings = PosConnection::query()->where('pos_connections.restaurant_id', $restaurantId)->whereNull('pos_connections.removed_at')
            ->join('branches', 'branches.id', '=', 'pos_connections.branch_id')->orderBy('branches.name')->toBase()
            ->get(['pos_connections.public_id as cid', 'branches.name as branch'])
            ->map(fn ($c): array => ['id' => (string) $c->cid, 'branch' => (string) $c->branch])->values()->all();

        return ApiResponse::data($this->connections->describe($model, withLog: true) + ['siblings' => $siblings, 'max_attempts' => max(1, (int) config('partners.webhooks.max_attempts', 10))]);
    }

    public function enable(Request $request, string $connection): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);

        return ApiResponse::data($this->connections->describe($this->connections->enable($this->find($connection), $request->user())));
    }

    public function disable(Request $request, string $connection): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        return ApiResponse::data($this->connections->describe($this->connections->disable($this->find($connection), $request->user(), $validated['reason'] ?? null)));
    }

    public function destroy(Request $request, string $connection): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);
        $this->connections->remove($this->find($connection), $request->user());

        return ApiResponse::noContent();
    }

    /** The POS webhook address, for a sandbox location without a restaurant behind it. */
    public function webhook(Request $request, string $connection): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);
        $validated = $request->validate([
            'url' => ['required', 'string', 'max:2048'],
            'event_types' => ['required', 'array', 'min:1'],
            'event_types.*' => ['string', Rule::in(PosPayloads::EVENT_TYPES)],
        ]);

        $made = $this->connections->setWebhook($this->find($connection), (string) $validated['url'], $validated['event_types'], $request->user());
        $request->attributes->set('idempotency_redact', ['data.secret']);

        return ApiResponse::data(['url' => $made['model']->url, 'event_types' => $made['model']->event_types, 'secret' => $made['secret']]);
    }

    /**
     * Stop one of the till's keys at once (a leaked or lost key). The
     * restaurant makes a new one in its portal.
     */
    public function revokeKey(Request $request, string $connection, string $key): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);
        $model = $this->find($connection);
        $found = PartnerApiKey::query()->where('pos_connection_id', $model->id)->where('public_id', $key)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        app(PartnerApps::class)->revokeKey($found, $request->user());

        return ApiResponse::data($this->connections->describe($model->fresh() ?? $model));
    }

    /**
     * A new signing secret for the till's webhook. Shown in this answer only;
     * the old one stops at once, so the till must be given the new one.
     */
    public function rotateSecret(Request $request, string $connection): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);
        $endpoint = $this->find($connection)->endpoint()->first()
            ?? throw DomainException::of(ErrorCode::ValidationFailed, ['webhook' => [__('This till has no webhook address yet.')]]);
        $rotated = app(PartnerApps::class)->rotateSecret($endpoint, $request->user());
        $request->attributes->set('idempotency_redact', ['data.secret']);

        return ApiResponse::data(['secret' => $rotated['secret']]);
    }

    public function test(Request $request, string $connection): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);

        return ApiResponse::data(PosConnections::delivery($this->connections->sendTest($this->find($connection), $request->user())), status: 202);
    }

    /** Sandbox only: a made-up order sent to the POS as order.created. */
    public function simulateOrder(Request $request, string $connection): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);
        $validated = $request->validate(['fulfilment' => ['nullable', Rule::in(['delivery', 'pickup'])]]);

        $link = $this->connections->simulateOrder($this->find($connection), $request->user(), (string) ($validated['fulfilment'] ?? 'delivery'));

        return ApiResponse::data(['order' => $link->sandbox_payload], status: 201);
    }

    public function resend(Request $request, string $connection, string $delivery): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);

        return ApiResponse::data(PosConnections::delivery($this->connections->resend($this->find($connection), $delivery, $request->user())));
    }

    /**
     * Sandbox credentials for a POS company, shown once: a test location, an
     * API key, a webhook signing secret, and a Postman environment with them.
     */
    public function sandboxCredentials(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPartnerManage);
        $validated = $request->validate([
            'provider_id' => ['required', 'uuid'],
            'branch_id' => ['nullable', 'uuid'],
            'webhook_url' => ['nullable', 'string', 'max:2048'],
        ]);

        $branch = isset($validated['branch_id'])
            ? (Branch::query()->where('public_id', $validated['branch_id'])->first() ?? throw DomainException::of(ErrorCode::ValidationFailed, ['branch_id' => [__('No such branch.')]]))
            : null;

        $issued = $this->sandbox->issue($this->provider((string) $validated['provider_id']), $request->user(), $branch, $validated['webhook_url'] ?? null);

        // Never kept for an idempotent replay: shown once, here.
        $request->attributes->set('idempotency_redact', ['data.api_key', 'data.webhook_secret', 'data.postman_environment']);

        return ApiResponse::data([
            'location_id' => $issued['location_id'],
            'api_key' => $issued['api_key'],
            'webhook_secret' => $issued['webhook_secret'],
            'base_url' => $issued['base_url'],
            'connection' => $this->connections->describe($issued['connection']),
            'postman_environment' => PosSandbox::postmanEnvironment($issued),
        ], status: 201);
    }

    private function find(string $id): PosConnection
    {
        return PosConnection::query()->where('public_id', $id)->first() ?? throw DomainException::of(ErrorCode::NotFound);
    }

    private function provider(string $id): PartnerApp
    {
        return PartnerApp::query()->where('public_id', $id)->first()
            ?? throw DomainException::of(ErrorCode::ValidationFailed, ['provider_id' => [__('No such partner app.')]]);
    }
}
