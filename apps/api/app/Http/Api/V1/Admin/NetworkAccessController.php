<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Accounts\AdminAccessRequests;
use App\Application\Accounts\AdminNetwork;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\AdminAccessRequest;
use App\Models\AdminNetworkAllowance;
use App\Support\Security\NetworkRange;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;

/**
 * Network access to the admin console, for the administrators who decide
 * it (docs/ops/admin-vpn.md): the addresses allowed in, and the "Request
 * access" requests waiting for a decision. Every change is in the audit
 * trail.
 */
final class NetworkAccessController extends Controller
{
    use RequiresPermission;

    public function __construct(
        private readonly AdminNetwork $network,
        private readonly AdminAccessRequests $requests,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminNetworkManage);

        $hours = (int) config('admin_network.request_hours', 24);

        return ApiResponse::data([
            /**
             * The address this request came from, as the API sees it.
             *
             * @var string|null
             */
            'your_address' => $request->ip(),
            // Off only where no fixed addresses are set (a laptop).
            'enforced' => $this->network->enforced(),
            /** @var string|null */
            'vpn_range' => $this->network->vpnRange(),
            /**
             * The server's fixed addresses (ADMIN_ALLOWED_IPS): changed in its settings only.
             *
             * @var list<string>
             */
            'fixed_ranges' => $this->network->fixedRanges(),
            'allowances' => AdminNetworkAllowance::query()->inForce()->with('addedBy')->orderBy('created_at')->get()
                ->map(fn (AdminNetworkAllowance $a): array => $this->allowance($a))->values()->all(),
            // The last ones removed or ended, newest first.
            'ended' => AdminNetworkAllowance::query()
                ->where(fn ($q) => $q->whereNotNull('revoked_at')->orWhere('expires_at', '<=', now()))
                ->with(['addedBy', 'revokedBy'])->orderByDesc('updated_at')->limit(20)->get()
                ->map(fn (AdminNetworkAllowance $a): array => $this->allowance($a))->values()->all(),
            'waiting' => AdminAccessRequest::query()
                ->where('status', AdminAccessRequest::WAITING)
                ->where('confirmed_at', '>', now()->subHours($hours))
                ->with('user')->orderBy('confirmed_at')->get()
                ->map(fn (AdminAccessRequest $r): array => $this->accessRequest($r, $request))->values()->all(),
            // Decided or expired in the last week, newest first.
            'recent' => AdminAccessRequest::query()
                ->whereIn('status', [AdminAccessRequest::APPROVED, AdminAccessRequest::DENIED])
                ->where('decided_at', '>', now()->subDays(7))
                ->with(['user', 'decidedBy'])->orderByDesc('decided_at')->limit(20)->get()
                ->map(fn (AdminAccessRequest $r): array => $this->accessRequest($r, $request))->values()->all(),
            'durations' => array_keys(AdminAccessRequests::DURATIONS),
        ]);
    }

    /** How many confirmed requests wait for a decision: the console's notice. */
    public function waiting(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminNetworkManage);

        return ApiResponse::data(['count' => $this->requests->waitingCount()]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminNetworkManage);

        $validated = $request->validate([
            'cidr' => ['required', 'string', 'max:60'],
            'label' => ['required', 'string', 'min:2', 'max:160'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);

        $allowance = $this->network->add(
            $validated['cidr'],
            $validated['label'],
            isset($validated['expires_at']) ? Carbon::parse((string) $validated['expires_at']) : null,
            $request->user(),
        );

        return ApiResponse::data($this->allowance($allowance->load('addedBy')), status: 201);
    }

    /** Stop allowing an address. The entry is kept, marked removed. */
    public function destroy(Request $request, string $allowance): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminNetworkManage);

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $model = AdminNetworkAllowance::where('public_id', $allowance)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $this->network->remove($model, $request->user(), $validated['reason'] ?? null, $request->ip());

        return ApiResponse::data($this->allowance($model->fresh(['addedBy', 'revokedBy']) ?? $model));
    }

    public function approve(Request $request, string $accessRequest): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminNetworkManage);

        $validated = $request->validate([
            'duration' => ['required', 'string', Rule::in(array_keys(AdminAccessRequests::DURATIONS))],
        ]);

        $model = $this->requests->approve($this->findRequest($accessRequest), $validated['duration'], $request->user());

        return ApiResponse::data($this->accessRequest($model->load(['user', 'decidedBy']), $request));
    }

    public function deny(Request $request, string $accessRequest): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminNetworkManage);

        $validated = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);

        $model = $this->requests->deny($this->findRequest($accessRequest), $validated['reason'] ?? null, $request->user());

        return ApiResponse::data($this->accessRequest($model->load(['user', 'decidedBy']), $request));
    }

    private function findRequest(string $publicId): AdminAccessRequest
    {
        return AdminAccessRequest::with('user')->where('public_id', $publicId)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    /** @return array<string, mixed> */
    private function allowance(AdminNetworkAllowance $a): array
    {
        $vpn = $this->network->vpnRange();

        return [
            'id' => $a->public_id,
            'cidr' => $a->cidr,
            'label' => $a->label,
            // manual | vpn | request
            'source' => $a->source,
            /** @var string|null */
            'added_by' => $a->addedBy?->name,
            'created_at' => $a->created_at?->toIso8601String(),
            'expires_at' => $a->expires_at?->toIso8601String(),
            'revoked_at' => $a->revoked_at?->toIso8601String(),
            /** @var string|null */
            'revoked_by' => $a->revokedBy?->name,
            'revoke_reason' => $a->revoke_reason,
            'in_force' => $a->isInForce(),
            // It holds the VPN's range: the last such entry cannot be removed.
            'covers_vpn' => $vpn !== null && NetworkRange::covers($a->cidr, $vpn),
        ];
    }

    /** @return array<string, mixed> */
    private function accessRequest(AdminAccessRequest $r, Request $request): array
    {
        return [
            'id' => $r->public_id,
            'status' => $r->status,
            'address' => $r->ip_address,
            'user_agent' => $r->user_agent,
            'requester' => [
                'id' => $r->user->public_id,
                'name' => $r->user->name,
                'email' => $r->user->email,
            ],
            // Nobody decides on their own request.
            'is_yours' => $r->user_id === $request->user()?->id,
            'requested_at' => $r->created_at?->toIso8601String(),
            'confirmed_at' => $r->confirmed_at?->toIso8601String(),
            'decided_at' => $r->decided_at?->toIso8601String(),
            /** @var string|null */
            'decided_by' => $r->decidedBy?->name,
            'decision_reason' => $r->decision_reason,
        ];
    }
}
