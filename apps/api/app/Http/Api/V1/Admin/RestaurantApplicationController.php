<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Restaurants\RestaurantOnboarding;
use App\Domain\Accounts\Permission;
use App\Domain\Restaurants\RestaurantStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\RestaurantApplication;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Restaurant applications, for administrators to review (audit G-120).
 */
final class RestaurantApplicationController extends Controller
{
    use RequiresPermission;

    public function __construct(private readonly RestaurantOnboarding $onboarding) {}

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRestaurantManage);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['submitted', 'approved', 'rejected'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $applications = RestaurantApplication::query()
            ->when(isset($validated['status']), fn ($q) => $q->where('status', $validated['status']))
            ->with(['restaurant', 'decider'])
            ->orderByRaw("status = 'submitted' desc")
            ->orderByDesc('created_at')
            ->paginate(min((int) ($validated['per_page'] ?? 25), 100));

        $applications->setCollection($applications->getCollection()->map(fn (RestaurantApplication $a): array => $this->present($a)));

        return ApiResponse::paginated($applications, [
            'waiting' => RestaurantApplication::query()->where('status', 'submitted')->count(),
        ]);
    }

    public function approve(Request $request, string $application): JsonResponse
    {
        // Approving creates an owner account, so it needs both permissions.
        $this->requirePermission($request, Permission::AdminRestaurantManage);
        $this->requirePermission($request, Permission::AdminOwnerManage);

        $validated = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        $result = $this->onboarding->approve($this->find($application), $request->user(), $validated['note'] ?? null);

        return ApiResponse::data($this->present($result['application']->load(['restaurant', 'decider'])) + [
            'invitation_sent' => $result['invitation_sent'],
        ]);
    }

    public function reject(Request $request, string $application): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRestaurantManage);

        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        $rejected = $this->onboarding->reject($this->find($application), $request->user(), $validated['reason']);

        return ApiResponse::data($this->present($rejected->load(['restaurant', 'decider'])));
    }

    private function find(string $publicId): RestaurantApplication
    {
        return RestaurantApplication::query()->where('public_id', $publicId)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    /** @return array<string, mixed> */
    private function present(RestaurantApplication $application): array
    {
        $restaurant = $application->restaurant;

        return [
            'id' => $application->public_id,
            'restaurant_name' => $application->restaurant_name,
            'contact_name' => $application->contact_name,
            'email' => $application->email,
            'phone' => $application->phone,
            'city' => $application->city,
            'address' => $application->address,
            'cuisine' => $application->cuisine,
            'branch_count' => $application->branch_count,
            'message' => $application->message,
            'status' => $application->status,
            'decision_reason' => $application->decision_reason,
            'decided_by' => $application->decider?->getAttribute('name'),
            'decided_at' => $application->decided_at?->toIso8601String(),
            'submitted_at' => $application->created_at?->toIso8601String(),
            /**
             * The same email sent the form again while this one was open
             * (staging report, finding 8): when, and what each said.
             *
             * @var list<array{at: string, restaurant_name: string, contact_name: string, phone: string, city: string, address: string, cuisine: string|null, branch_count: int, message: string|null}>
             */
            'resubmissions' => array_values($application->resubmissions ?? []),
            'resubmitted_at' => $application->resubmitted_at?->toIso8601String(),
            'restaurant' => $restaurant === null ? null : [
                'id' => $restaurant->public_id,
                'name' => $restaurant->name,
                'status' => $restaurant->getAttribute('status') instanceof RestaurantStatus
                    ? $restaurant->getAttribute('status')->value
                    : (string) $restaurant->getAttribute('status'),
                'setup' => $this->onboarding->checklist($restaurant),
            ],
        ];
    }
}
