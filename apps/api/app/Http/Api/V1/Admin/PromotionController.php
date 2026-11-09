<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Promotions\ExploreRanking;
use App\Application\Promotions\PromotionService;
use App\Domain\Accounts\Permission;
use App\Domain\Promotions\PromotionPlacement;
use App\Domain\Promotions\PromotionState;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Promotion;
use App\Models\Restaurant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class PromotionController extends Controller
{
    use RequiresPermission;

    public function __construct(
        private readonly PromotionService $promotions,
        private readonly ExploreRanking $ranking,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPromotionManage);

        $validated = $request->validate([
            'state' => ['nullable', Rule::in(array_map(fn ($s) => $s->value, PromotionState::cases()))],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $promotions = Promotion::query()
            ->when(isset($validated['state']), fn ($q) => $q->where('state', $validated['state']))
            ->with(['restaurant', 'branch', 'creator', 'editor'])
            ->orderByDesc('priority')
            ->orderBy('id')
            ->paginate(min((int) ($validated['per_page'] ?? 25), 100));

        $promotions->setCollection($promotions->getCollection()->map(fn (Promotion $p): array => $this->payload($p)));

        return ApiResponse::paginated($promotions);
    }

    public function store(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPromotionManage);

        $validated = $request->validate([
            'restaurant_id' => ['required', 'uuid'],
            'branch_id' => ['nullable', 'uuid'],
            'placement' => ['required', Rule::in(array_map(fn ($p) => $p->value, PromotionPlacement::cases()))],
            'priority' => ['required', 'integer', 'min:0', 'max:1000'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
        ]);

        $restaurant = Restaurant::where('public_id', $validated['restaurant_id'])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $branchId = null;

        if (! empty($validated['branch_id'])) {
            $branch = Branch::where('public_id', $validated['branch_id'])
                ->where('restaurant_id', $restaurant->id)
                ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound, [
                    'branch_id' => __('That branch does not belong to the chosen restaurant.'),
                ]));
            $branchId = $branch->id;
        }

        $promotion = $this->promotions->create([
            'restaurant_id' => $restaurant->id,
            'branch_id' => $branchId,
            'placement' => $validated['placement'],
            'priority' => $validated['priority'],
            'starts_at' => $validated['starts_at'],
            'ends_at' => $validated['ends_at'] ?? null,
        ], $request->user());

        return ApiResponse::data($this->payload($promotion->load(['restaurant', 'branch', 'creator'])), status: 201);
    }

    public function update(Request $request, string $promotion): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPromotionManage);

        $validated = $request->validate([
            'placement' => ['sometimes', Rule::in(array_map(fn ($p) => $p->value, PromotionPlacement::cases()))],
            'priority' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'starts_at' => ['sometimes', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
        ]);

        $updated = $this->promotions->update($this->find($promotion), $validated, $request->user());

        return ApiResponse::data($this->payload($updated->load(['restaurant', 'branch', 'creator', 'editor'])));
    }

    public function changeState(Request $request, string $promotion): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPromotionManage);

        $validated = $request->validate([
            'state' => ['required', Rule::in(['active', 'paused', 'stopped'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $updated = $this->promotions->changeState(
            $this->find($promotion),
            PromotionState::from($validated['state']),
            $request->user(),
            $validated['reason'] ?? null,
        );

        return ApiResponse::data($this->payload($updated->load(['restaurant', 'branch', 'creator', 'editor'])));
    }

    /**
     * The ordering the Customer Explore API would return right now.
     *
     * Calls the same service Explore uses rather than reimplementing it. A
     * preview computed separately would eventually disagree with reality, and
     * an administrator would be deciding from a picture that was never true.
     */
    public function preview(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPromotionManage);

        $validated = $request->validate([
            'placement' => ['nullable', Rule::in(array_map(fn ($p) => $p->value, PromotionPlacement::cases()))],
        ]);

        $placement = PromotionPlacement::from($validated['placement'] ?? PromotionPlacement::ExploreFeatured->value);

        $branches = Branch::with(['restaurant', 'deliveryZone'])->orderBy('id')->get();

        $ordered = $this->ranking->order($branches, $placement);

        return ApiResponse::data([
            'placement' => $placement->value,
            'generated_at' => now()->toIso8601String(),
            'results' => $ordered->map(fn (array $row): array => [
                'restaurant' => $row['branch']->restaurant->name,
                'branch' => $row['branch']->name,
                'promoted' => $row['promoted'],
                'priority' => $row['priority'],
                /*
                 * Placement and orderability are reported separately on
                 * purpose. A promoted branch that is closed still sorts first
                 * and is still not orderable - promotion buys position, never
                 * permission - and an administrator should be able to see that
                 * distinction before activating anything.
                 */
                'orderable' => $row['orderable'],
            ])->values()->all(),
        ]);
    }

    private function find(string $publicId): Promotion
    {
        return Promotion::where('public_id', $publicId)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    private function payload(Promotion $promotion): array
    {
        return [
            'id' => $promotion->public_id,
            'type' => $promotion->type,
            'restaurant' => $promotion->restaurant->name,
            'restaurant_status' => $promotion->restaurant->status->value,
            'branch' => $promotion->branch?->name,
            'placement' => $promotion->placement->value,
            'placement_label' => $promotion->placement->label(),
            'priority' => $promotion->priority,
            'state' => $promotion->state->value,
            'state_label' => $promotion->state->label(),
            'starts_at' => $promotion->starts_at->toIso8601String(),
            'ends_at' => $promotion->ends_at?->toIso8601String(),
            'within_window' => $promotion->isWithinWindow(),
            'created_by' => $promotion->creator?->name,
            'updated_by' => $promotion->editor?->name,
            'created_at' => $promotion->created_at->toIso8601String(),
        ];
    }
}
