<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Disputes\AutoResolution;
use App\Application\Disputes\DisputePhotos;
use App\Application\Disputes\Disputes;
use App\Domain\Accounts\Permission;
use App\Domain\Accounts\Role;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Resources\FinancePresenter;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Dispute;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Investigating and resolving disputes (audit G-123).
 */
final class DisputeController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDisputeManage);
        $validated = $request->validate(['status' => ['nullable', Rule::in(['open', 'investigating', 'resolved', 'rejected'])]]);

        // Problems with orders in the administrator's cities only (tracker
        // B1; security review).
        $disputes = $this->inAdminCities(Dispute::query(), 'order.branch.city_id')
            ->when(isset($validated['status']), fn ($q) => $q->where('status', $validated['status']))
            ->with(['order', 'assignee'])
            ->orderByRaw("case when status in ('open', 'investigating') then 0 else 1 end")
            ->orderByDesc('id')
            ->paginate(50);
        $disputes->setCollection($disputes->getCollection()->map(fn (Dispute $d): array => FinancePresenter::dispute($d)));

        return ApiResponse::paginated($disputes, meta: ['resolutions' => Disputes::RESOLUTIONS]);
    }

    public function show(Request $request, string $dispute, Disputes $disputes): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDisputeManage);
        $model = $this->find($dispute);

        // With its support case (reference, reply-by time) and the
        // customer's photos (plan S2).
        return ApiResponse::data([...FinancePresenter::dispute($model, withEvents: true), ...$disputes->forStaff($model)]);
    }

    /**
     * One of the customer's photos on a report (plan S2), for the console's
     * own route: permission checked and each view audited, never a link.
     */
    public function photo(Request $request, string $dispute, string $photo, DisputePhotos $photos): Response
    {
        $this->requirePermission($request, Permission::AdminDisputeManage);

        return new Response($photos->openForStaff($this->find($dispute), $photo, $request->user()), 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'inline; filename="photo.jpg"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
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

        return ApiResponse::data([...FinancePresenter::dispute($updated->load(['order', 'assignee']), withEvents: true), ...$disputes->forStaff($updated)]);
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

    /** The automatic resolution rules (package "After ordering"). */
    public function autoResolution(Request $request, AutoResolution $auto): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDisputeManage);

        return ApiResponse::data($auto->rules() + ['reason_choices' => array_keys((array) config('support.auto_resolution.reasons'))]);
    }

    /** Change the rules; on the audit trail with what they were before. */
    public function updateAutoResolution(Request $request, AutoResolution $auto): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDisputeManage);

        $reasons = array_keys((array) config('support.auto_resolution.reasons'));
        $rules = [
            'enabled' => ['sometimes', 'boolean'],
            'daily_count_per_customer' => ['sometimes', 'integer', 'between:0,20'],
            'daily_centimes_per_customer' => ['sometimes', 'integer', 'between:0,100000000'],
            'max_claims_30_days' => ['sometimes', 'integer', 'between:1,50'],
            'min_delivered_orders' => ['sometimes', 'integer', 'between:0,100'],
            'within_hours' => ['sometimes', 'integer', 'between:1,720'],
            'reasons' => ['sometimes', 'array:'.implode(',', $reasons)],
        ];
        foreach ($reasons as $reason) {
            $rules["reasons.{$reason}.enabled"] = ['sometimes', 'boolean'];
            $rules["reasons.{$reason}.max_centimes"] = ['sometimes', 'integer', 'between:0,100000000'];
            $rules["reasons.{$reason}.outcome"] = ['sometimes', Rule::in(['points', 'refund'])];
            $rules["reasons.{$reason}.charge_restaurant"] = ['sometimes', 'boolean'];
            $rules["reasons.{$reason}.photo_required"] = ['sometimes', 'boolean'];
        }

        $validated = $request->validate($rules);

        return ApiResponse::data($auto->change(self::typed($validated, (array) config('support.auto_resolution')), $request->user())
            + ['reason_choices' => $reasons]);
    }

    /**
     * Typed as the defaults are, so "5" from a form is stored as 5.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $defaults
     * @return array<string, mixed>
     */
    private static function typed(array $values, array $defaults): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            $default = $defaults[$key] ?? null;
            $out[$key] = match (true) {
                is_array($value) => self::typed($value, is_array($default) ? $default : []),
                is_bool($default) => (bool) $value,
                is_int($default) => (int) $value,
                default => $value,
            };
        }

        return $out;
    }

    private function find(string $publicId): Dispute
    {
        return $this->inAdminCities(Dispute::query(), 'order.branch.city_id')->where('public_id', $publicId)->with(['order', 'assignee'])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }
}
