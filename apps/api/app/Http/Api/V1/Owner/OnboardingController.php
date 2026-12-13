<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Audit\AuditLogger;
use App\Application\Cities\CityDirectory;
use App\Application\Restaurants\RestaurantOnboarding;
use App\Domain\Restaurants\RestaurantStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Resources\BranchResource;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Restaurant;
use App\Models\RestaurantUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The owner's side of joining TastyLife (audit G-120): the setup checklist,
 * the restaurant's profile, its branches, and asking to go live.
 *
 * Only the restaurant's owner - not its staff - edits the profile or adds a
 * branch. Hours and the menu are set on their usual pages.
 */
final class OnboardingController extends Controller
{
    use ResolvesOwnerBranch;

    public function __construct(
        private readonly RestaurantOnboarding $onboarding,
        private readonly AuditLogger $audit,
        private readonly CityDirectory $cities,
    ) {}

    public function setup(Request $request, string $restaurant): JsonResponse
    {
        $model = $this->restaurantFor($request, $restaurant);

        return ApiResponse::data($this->payload($model));
    }

    public function updateProfile(Request $request, string $restaurant): JsonResponse
    {
        $validated = $request->validate([
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'cuisine' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        $model = $this->ownedRestaurant($request, $restaurant);
        $before = ['description' => $model->description, 'cuisine' => $model->getAttribute('cuisine')];

        $model->forceFill($validated)->save();

        $this->audit->record('restaurant.profile_updated', $model, $this->user($request), before: $before, after: $validated);

        return ApiResponse::data($this->payload($model->fresh() ?? $model));
    }

    /**
     * A new branch: where it is, so delivery areas and fees can be worked
     * out from its position. Opening hours are set on the hours page.
     */
    public function storeBranch(Request $request, string $restaurant): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'address' => ['required', 'string', 'max:255'],
            'city' => ['required', 'string', 'max:120'],
            'lat' => ['required', 'numeric', 'between:-90,90'],
            'lng' => ['required', 'numeric', 'between:-180,180'],
            'contact_phone' => ['nullable', 'string', 'max:32'],
            // Shown to customers on the restaurant page (QA TL-029); left
            // empty, no number is shown.
            'public_phone' => ['nullable', 'string', 'max:32'],
            'preparation_minutes' => ['nullable', 'integer', 'between:5,180'],
        ]);

        $model = $this->ownedRestaurant($request, $restaurant);

        // The city the owner typed, when it is one the platform runs in;
        // otherwise the restaurant's own city (audit G-117). The branch keeps
        // that city's clock.
        $cityId = $this->cities->named($validated['city'])?->getKey() ?? $model->getAttribute('city_id');

        $branch = Branch::create([
            'restaurant_id' => $model->id,
            'name' => $validated['name'],
            'address' => $validated['address'],
            'city_id' => $cityId,
            'lat' => (float) $validated['lat'],
            'lng' => (float) $validated['lng'],
            'timezone' => $this->cities->timezone($cityId === null ? null : (int) $cityId),
            'status' => 'active',
            'preparation_minutes' => (int) ($validated['preparation_minutes'] ?? 20),
            'contact_phone' => $validated['contact_phone'] ?? null,
            'public_phone' => $validated['public_phone'] ?? null,
        ]);

        $this->audit->record('branch.created', $branch, $this->user($request), after: [
            'name' => $branch->name,
            'restaurant' => $model->name,
        ]);

        return ApiResponse::data(BranchResource::make($branch->fresh() ?? $branch), status: 201);
    }

    public function submit(Request $request, string $restaurant): JsonResponse
    {
        $model = $this->ownedRestaurant($request, $restaurant);

        $this->onboarding->submitForReview($model, $this->user($request));

        return ApiResponse::data($this->payload($model->fresh() ?? $model));
    }

    /** @return array<string, mixed> */
    private function payload(Restaurant $restaurant): array
    {
        return [
            'id' => $restaurant->public_id,
            'name' => $restaurant->name,
            'status' => $restaurant->getAttribute('status') instanceof RestaurantStatus
                ? $restaurant->getAttribute('status')->value
                : (string) $restaurant->getAttribute('status'),
            'description' => $restaurant->description,
            'cuisine' => $restaurant->getAttribute('cuisine'),
            ...$this->onboarding->checklist($restaurant),
            /**
             * What the application said about the first branch, to start the
             * "Add a branch" form with (staging report, finding 9). Null once
             * the restaurant has a branch, or when it did not apply online.
             *
             * @var array{name: string, address: string, city: string, branch_count: int}|null
             */
            'from_application' => $this->onboarding->firstBranchFromApplication($restaurant),
        ];
    }

    private function ownedRestaurant(Request $request, string $publicId): Restaurant
    {
        $restaurant = $this->restaurantFor($request, $publicId);

        $isOwner = RestaurantUser::query()
            ->where('restaurant_id', $restaurant->id)
            ->where('user_id', $this->user($request)->id)
            ->where('role', 'owner')
            ->exists();

        if (! $isOwner) {
            throw DomainException::of(ErrorCode::Forbidden, message: __('Only the restaurant owner can change this.'));
        }

        return $restaurant;
    }
}
