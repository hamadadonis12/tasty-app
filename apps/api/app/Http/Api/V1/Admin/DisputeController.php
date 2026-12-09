<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Disputes\Disputes;
use App\Domain\Accounts\Permission;
use App\Domain\Accounts\Role;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Resources\FinancePresenter;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Dispute;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Investigating and resolving disputes (audit G-123).
 */
final class DisputeController extends Controller
{
    use RequiresPermission;

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDisputeManage);
        $validated = $request->validate(['status' => ['nullable', Rule::in(['open', 'investigating', 'resolved', 'rejected'])]]);

        $disputes = Dispute::query()
            ->when(isset($validated['status']), fn ($q) => $q->where('status', $validated['status']))
            ->with(['order', 'assignee'])
            ->orderByRaw("case when status in ('open', 'investigating') then 0 else 1 end")
            ->orderByDesc('id')
            ->paginate(50);
        $disputes->setCollection($disputes->getCollection()->map(fn (Dispute $d): array => FinancePresenter::dispute($d)));

        return ApiResponse::paginated($disputes, meta: ['resolutions' => Disputes::RESOLUTIONS]);
    }

    public function show(Request $request, string $dispute): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDisputeManage);

        return ApiResponse::data(FinancePresenter::dispute($this->find($dispute), withEvents: true));
    }

    public function transition(Request $request, string $dispute, Disputes $disputes): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDisputeManage);
        $validated = $request->validate([
            'status' => ['required', Rule::in(['investigating', 'resolved', 'rejected'])],
            'resolution_code' => ['required_if:status,resolved', 'nullable', Rule::in(Disputes::RESOLUTIONS)],
            'resolution_amount_minor' => ['nullable', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);

        $updated = $disputes->transition($this->find($dispute), $validated['status'], $request->user(),
            $validated['resolution_code'] ?? null,
            isset($validated['resolution_amount_minor']) ? (int) $validated['resolution_amount_minor'] : null,
            $validated['note'] ?? null);

        return ApiResponse::data(FinancePresenter::dispute($updated->load(['order', 'assignee']), withEvents: true));
    }

    public function assign(Request $request, string $dispute, Disputes $disputes): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDisputeManage);
        $validated = $request->validate(['assignee_id' => ['present', 'nullable', 'uuid']]);

        $assignee = null;
        if ($validated['assignee_id'] !== null) {
            $assignee = User::where('public_id', $validated['assignee_id'])->first();
            if ($assignee === null || ! $assignee->hasRole(Role::TastyLifeAdmin->value)) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['assignee_id' => [__('Choose a TastyLife administrator.')]]);
            }
        }

        $updated = $disputes->assign($this->find($dispute), $assignee, $request->user());

        return ApiResponse::data(FinancePresenter::dispute($updated->load(['order', 'assignee']), withEvents: true));
    }

    public function comment(Request $request, string $dispute, Disputes $disputes): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDisputeManage);
        $validated = $request->validate([
            'note' => ['required', 'string', 'max:2000'],
            // Internal unless the administrator says the restaurant may read
            // it (review L5): notes are usually investigation notes.
            'internal' => ['sometimes', 'boolean'],
        ]);
        $model = $this->find($dispute);
        $disputes->comment($model, 'admin', $request->user(), $validated['note'], (bool) ($validated['internal'] ?? true));

        return ApiResponse::data(FinancePresenter::dispute($model, withEvents: true), status: 201);
    }

    private function find(string $publicId): Dispute
    {
        return Dispute::where('public_id', $publicId)->with(['order', 'assignee'])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }
}
