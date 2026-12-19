<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Growth\LoyaltyProgramme;
use App\Domain\Accounts\Permission;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The console's "Points rules" (TastyLife Plus package): how many points an
 * order earns, what a point is worth, the Plus multiplier, expiry, what
 * points buy, the limits and the on/off switch. Each save is in the audit
 * trail with what it was before. The tiers keep their own endpoints
 * (GET/PATCH /admin/loyalty-tiers) and are shown on the same page.
 */
final class LoyaltyProgrammeController extends Controller
{
    use RequiresPermission;

    public function __construct(private readonly LoyaltyProgramme $programme) {}

    public function show(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);

        return ApiResponse::data($this->programme->rules());
    }

    public function update(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);

        $validated = $request->validate([
            'enabled' => ['sometimes', 'boolean'],
            'points_per_1000_fc' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'point_value_centimes' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'plus_multiplier_percent' => ['sometimes', 'integer', 'min:100', 'max:500'],
            'expiry_months' => ['sometimes', 'integer', 'min:0', 'max:60'],
            'expiry_warning_days' => ['sometimes', 'integer', 'min:1', 'max:90'],
            'caps' => ['sometimes', 'array'],
            'caps.max_points_per_order' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
            'caps.max_share_of_food_percent' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'caps.max_earned_per_order' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
            'redeem' => ['sometimes', 'array'],
            'redeem.quick_points' => ['sometimes', 'array', 'max:6'],
            'redeem.quick_points.*' => ['integer', 'min:1', 'max:10000000', 'distinct'],
            'redeem.free_delivery_voucher' => ['sometimes', 'array'],
            'redeem.free_delivery_voucher.enabled' => ['sometimes', 'boolean'],
            'redeem.free_delivery_voucher.points' => ['sometimes', 'integer', 'min:1', 'max:10000000'],
            'redeem.free_delivery_voucher.valid_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            // The monthly order challenge: up to 8 milestones.
            'challenge' => ['sometimes', 'array'],
            'challenge.enabled' => ['sometimes', 'boolean'],
            'challenge.milestones' => ['sometimes', 'array', 'max:8'],
            'challenge.milestones.*.orders' => ['required', 'integer', 'min:1', 'max:200', 'distinct'],
            'challenge.milestones.*.points' => ['required', 'integer', 'min:1', 'max:10000000'],
            // The on-time promise: points when an order arrives late.
            'on_time' => ['sometimes', 'array'],
            'on_time.enabled' => ['sometimes', 'boolean'],
            'on_time.late_minutes' => ['sometimes', 'integer', 'min:5', 'max:120'],
            'on_time.points' => ['sometimes', 'integer', 'min:1', 'max:100000'],
        ]);

        return ApiResponse::data($this->programme->save($validated, $request->user()));
    }
}
