<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Monitoring\StatusPage;
use App\Domain\Accounts\Permission;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The console's "Status page" (enterprise gaps A8): set a component's state
 * by hand, and write incident notes in English and French for the public
 * status site. Needs admin.status_page.manage (Super admin and Operations
 * dispatcher; staging report, finding 3). Every change is audited.
 */
final class StatusPageController extends Controller
{
    use RequiresPermission;

    public function __construct(private readonly StatusPage $status) {}

    public function show(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminStatusPageManage);

        return ApiResponse::data($this->status->forAdmin());
    }

    public function overrideComponent(Request $request, string $component): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminStatusPageManage);
        $validated = $request->validate([
            'state' => ['present', 'nullable', Rule::in(StatusPage::STATES)],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        $this->status->overrideComponent($component, $validated['state'], $validated['note'] ?? null, $request->user());

        return ApiResponse::data($this->status->forAdmin());
    }

    public function storeIncident(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminStatusPageManage);
        $validated = $request->validate([
            'title_en' => ['required', 'string', 'max:160'],
            'title_fr' => ['required', 'string', 'max:160'],
            'impact' => ['required', Rule::in(StatusPage::IMPACTS)],
            'status' => ['required', Rule::in(StatusPage::INCIDENT_STATUSES)],
            'components' => ['required', 'array', 'min:1'],
            'components.*' => [Rule::in($this->status->componentKeys()), 'distinct'],
            'body_en' => ['required', 'string', 'max:2000'],
            'body_fr' => ['required', 'string', 'max:2000'],
        ]);

        $incident = $this->status->openIncident($validated, $request->user());

        return ApiResponse::data(['id' => $incident->public_id] + $this->status->forAdmin(), status: 201);
    }

    public function storeUpdate(Request $request, string $incident): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminStatusPageManage);
        $validated = $request->validate([
            'status' => ['required', Rule::in(StatusPage::INCIDENT_STATUSES)],
            'impact' => ['sometimes', Rule::in(StatusPage::IMPACTS)],
            'components' => ['sometimes', 'array', 'min:1'],
            'components.*' => [Rule::in($this->status->componentKeys()), 'distinct'],
            'body_en' => ['required', 'string', 'max:2000'],
            'body_fr' => ['required', 'string', 'max:2000'],
        ]);

        $this->status->addUpdate($this->status->incident($incident), $validated, $request->user());

        return ApiResponse::data($this->status->forAdmin(), status: 201);
    }
}
