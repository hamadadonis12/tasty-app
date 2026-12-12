<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Integrations\PosAttention;
use App\Application\Integrations\PosConnections;
use App\Application\Integrations\PosPayloads;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\PosConnection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The owner portal's Integrations page (docs/integrations/pos-api.md,
 * "Connecting a location"): the branch's POS connection, switched on by the
 * restaurant; the location id and API key it gives the POS; the POS's
 * webhook address and signing secret; which events to send; a test; and the
 * delivery log with re-send.
 *
 * Managing it needs the owner's staff permission (owner.staff.manage): it
 * hands out a key that acts on the branch's orders. Kitchen staff who may
 * see orders read the fallback state (attention), which rings the portal
 * when the POS does not take an order.
 */
final class IntegrationController extends Controller
{
    use ResolvesOwnerBranch;

    public function __construct(private readonly PosConnections $connections) {}

    public function show(Request $request, string $branch): JsonResponse
    {
        $model = $this->authorizedBranchFor($request, $branch, 'manageIntegration');
        $connection = $this->maybeConnectionOf($model);

        return ApiResponse::data([
            'connection' => $connection === null ? null : $this->connections->describe($connection, withLog: true),
            'event_types' => PosPayloads::EVENT_TYPES,
            'webhooks_enabled' => (bool) config('partners.webhooks.enabled'),
            'docs_url' => 'https://github.com/hagsak/tastylife-mobile-app-and-portals-/blob/main/docs/integrations/pos-api.md',
        ]);
    }

    public function enable(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate(['auto_accept' => ['sometimes', 'boolean']]);
        $connection = $this->connectionOf($this->authorizedBranchFor($request, $branch, 'manageIntegration'));
        $this->connections->enable($connection, $this->user($request), array_key_exists('auto_accept', $validated) ? (bool) $validated['auto_accept'] : null);

        return $this->show($request, $branch);
    }

    public function update(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate(['auto_accept' => ['required', 'boolean']]);
        $connection = $this->connectionOf($this->authorizedBranchFor($request, $branch, 'manageIntegration'));
        $this->connections->setAutoAccept($connection, (bool) $validated['auto_accept'], $this->user($request));

        return $this->show($request, $branch);
    }

    public function disable(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        $connection = $this->connectionOf($this->authorizedBranchFor($request, $branch, 'manageIntegration'));
        $this->connections->disable($connection, $this->user($request), $validated['reason'] ?? null);

        return $this->show($request, $branch);
    }

    /** A new API key for the POS. `key` is shown in this answer only. */
    public function issueKey(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate(['name' => ['required', 'string', 'max:120']]);
        $connection = $this->connectionOf($this->authorizedBranchFor($request, $branch, 'manageIntegration'));
        $issued = $this->connections->issueKey($connection, (string) $validated['name'], $this->user($request));
        $request->attributes->set('idempotency_redact', ['data.key']);

        return ApiResponse::data(['id' => $issued['model']->public_id, 'key' => $issued['key']], status: 201);
    }

    public function rotateKey(Request $request, string $branch, string $key): JsonResponse
    {
        $validated = $request->validate(['grace_hours' => ['nullable', 'integer', 'min:0', 'max:168']]);
        $connection = $this->connectionOf($this->authorizedBranchFor($request, $branch, 'manageIntegration'));
        $issued = $this->connections->rotateKey($connection, $key, $this->user($request), (int) ($validated['grace_hours'] ?? 0));
        $request->attributes->set('idempotency_redact', ['data.key']);

        return ApiResponse::data(['id' => $issued['model']->public_id, 'key' => $issued['key']], status: 201);
    }

    public function revokeKey(Request $request, string $branch, string $key): JsonResponse
    {
        $connection = $this->connectionOf($this->authorizedBranchFor($request, $branch, 'manageIntegration'));
        $this->connections->revokeKey($connection, $key, $this->user($request));

        return $this->show($request, $branch);
    }

    /** The POS's webhook address and events. The first save answers the signing secret, once. */
    public function webhook(Request $request, string $branch): JsonResponse
    {
        $validated = $request->validate([
            'url' => ['required', 'string', 'max:2048'],
            'event_types' => ['required', 'array', 'min:1'],
            'event_types.*' => ['string', Rule::in(PosPayloads::EVENT_TYPES)],
        ]);
        $connection = $this->connectionOf($this->authorizedBranchFor($request, $branch, 'manageIntegration'));
        $made = $this->connections->setWebhook($connection, (string) $validated['url'], $validated['event_types'], $this->user($request));
        $request->attributes->set('idempotency_redact', ['data.secret']);

        return ApiResponse::data(['url' => $made['model']->url, 'event_types' => $made['model']->event_types, 'secret' => $made['secret']]);
    }

    public function rotateSecret(Request $request, string $branch): JsonResponse
    {
        $connection = $this->connectionOf($this->authorizedBranchFor($request, $branch, 'manageIntegration'));
        $made = $this->connections->rotateSecret($connection, $this->user($request));
        $request->attributes->set('idempotency_redact', ['data.secret']);

        return ApiResponse::data(['secret' => $made['secret']]);
    }

    public function test(Request $request, string $branch): JsonResponse
    {
        $connection = $this->connectionOf($this->authorizedBranchFor($request, $branch, 'manageIntegration'));

        return ApiResponse::data(PosConnections::delivery($this->connections->sendTest($connection, $this->user($request))), status: 202);
    }

    public function deliveries(Request $request, string $branch): JsonResponse
    {
        $connection = $this->connectionOf($this->authorizedBranchFor($request, $branch, 'manageIntegration'));

        return ApiResponse::data($this->connections->deliveries($connection, (int) $request->integer('limit', 50)));
    }

    public function resend(Request $request, string $branch, string $delivery): JsonResponse
    {
        $connection = $this->connectionOf($this->authorizedBranchFor($request, $branch, 'manageIntegration'));

        return ApiResponse::data(PosConnections::delivery($this->connections->resend($connection, $delivery, $this->user($request))));
    }

    /**
     * For the kitchen screen: is a POS connected and working, and which new
     * orders need a person (the POS did not get them, or nobody accepted them).
     */
    public function attention(Request $request, string $branch): JsonResponse
    {
        return ApiResponse::data(app(PosAttention::class)->forBranch($this->authorizedBranchFor($request, $branch, 'viewOrders')));
    }

    private function maybeConnectionOf(Branch $branch): ?PosConnection
    {
        return PosConnection::query()->where('branch_id', $branch->id)
            ->where('environment', PosConnection::PRODUCTION)->whereNull('removed_at')->first();
    }

    private function connectionOf(Branch $branch): PosConnection
    {
        return $this->maybeConnectionOf($branch)
            ?? throw DomainException::of(ErrorCode::NotFound, [], __('No POS is connected to this branch yet. TastyLife sets the connection up: contact your account manager.'));
    }
}
