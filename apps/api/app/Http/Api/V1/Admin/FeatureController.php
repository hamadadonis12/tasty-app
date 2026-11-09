<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Features\FeatureFlags;
use App\Domain\Accounts\Permission;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Feature flags for administrators: see them, and force one on or off for
 * everyone - with a reason, written to the audit trail.
 */
final class FeatureController extends Controller
{
    use RequiresPermission;

    public function __construct(private readonly FeatureFlags $flags) {}

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFeatureManage);

        return ApiResponse::data($this->flags->all());
    }

    public function update(Request $request, string $feature): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFeatureManage);

        $validated = $request->validate([
            'override' => ['present', 'nullable', Rule::in(['on', 'off'])],
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $this->flags->override($feature, $validated['override'], $request->user(), $validated['reason']);

        return ApiResponse::data(collect($this->flags->all())->firstWhere('name', $feature));
    }
}
