<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Promotions\OfferService;
use App\Application\Restaurants\RestaurantAccess;
use App\Domain\Accounts\Permission;
use App\Domain\Promotions\OfferKind;
use App\Domain\Promotions\OfferScope;
use App\Domain\Promotions\PromotionState;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Resources\RestaurantOfferPresenter;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Offer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Offers a restaurant runs itself (restaurant portal, "Offers").
 *
 * Needs the menu permission: an offer changes what dishes cost. An offer for
 * the whole restaurant needs access to every branch; staff kept to one branch
 * make offers for that branch only.
 */
final class OfferController extends Controller
{
    use ResolvesOwnerBranch;

    public function __construct(
        private readonly OfferService $offers,
        private readonly RestaurantAccess $access,
    ) {}

    /** Offers that apply to this branch: its own and the restaurant-wide ones. */
    public function index(Request $request, string $branch): JsonResponse
    {
        $model = $this->branchFor($request, $branch);
        $this->authorizeOffers($request);

        $offers = Offer::where('restaurant_id', $model->getAttribute('restaurant_id'))
            ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $model->getKey()))
            ->with('branch')
            ->orderByRaw("case state when 'active' then 0 when 'scheduled' then 1 when 'paused' then 2 else 3 end")
            ->orderByDesc('id')
            ->limit(200)
            ->get();

        return ApiResponse::data(
            $offers->map(fn (Offer $o): array => RestaurantOfferPresenter::forOwner($o, $this->timezone($model)))->values()->all(),
            meta: ['require_approval' => $this->offers->settings()['require_approval'],
                'whole_restaurant_allowed' => $this->holdsWholeRestaurant($request, $model)],
        );
    }

    /** What customers would read, for the form as it stands. Saves nothing. */
    public function preview(Request $request, string $branch): JsonResponse
    {
        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeOffers($request);
        $input = $this->input($request, $model);

        $draft = $this->offers->draft($model->restaurant, $input);

        return ApiResponse::data(RestaurantOfferPresenter::customerText($draft, $this->timezone($model)));
    }

    public function store(Request $request, string $branch): JsonResponse
    {
        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeOffers($request);

        $offer = $this->offers->create($model->restaurant, $this->input($request, $model), $this->user($request));

        return ApiResponse::data(RestaurantOfferPresenter::forOwner($offer->load('branch'), $this->timezone($model)), status: 201);
    }

    public function update(Request $request, string $branch, string $offer): JsonResponse
    {
        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeOffers($request);
        $record = $this->offerFor($request, $model, $offer);

        $updated = $this->offers->update($record, $this->input($request, $model, partial: true), $this->user($request));

        return ApiResponse::data(RestaurantOfferPresenter::forOwner($updated->load('branch'), $this->timezone($model)));
    }

    /** Pause, resume or end. */
    public function state(Request $request, string $branch, string $offer): JsonResponse
    {
        $validated = $request->validate(['state' => ['required', Rule::in(['paused', 'active', 'stopped'])]]);
        $model = $this->writableBranchFor($request, $branch);
        $this->authorizeOffers($request);
        $record = $this->offerFor($request, $model, $offer);

        $changed = $this->offers->changeState($record, PromotionState::from($validated['state']), $this->user($request));

        return ApiResponse::data(RestaurantOfferPresenter::forOwner($changed->load('branch'), $this->timezone($model)));
    }

    /** @return array<string, mixed> */
    private function input(Request $request, Branch $branch, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';
        $validated = $request->validate([
            'name' => [$required, 'string', 'min:2', 'max:80'],
            'kind' => [$required, Rule::in(OfferKind::codes())],
            'percent_bps' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10000'],
            'amount_minor' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000'],
            'max_discount_minor' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000000'],
            'buy_quantity' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:20'],
            'get_quantity' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:20'],
            'scope' => ['sometimes', Rule::in(OfferScope::codes())],
            'target_ids' => ['sometimes', 'array', 'max:200'],
            'target_ids.*' => ['uuid'],
            'min_subtotal_minor' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'schedule' => ['sometimes', 'nullable', 'array', 'max:7'],
            'schedule.*.days' => ['required', 'array', 'min:1', 'max:7'],
            'schedule.*.days.*' => ['integer', 'between:1,7'],
            'schedule.*.from' => ['required', 'string', 'size:5'],
            'schedule.*.to' => ['required', 'string', 'size:5'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            'max_uses_total' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'max_uses_per_customer' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            // "branch": this branch only; "restaurant": every branch.
            'applies_to' => ['sometimes', Rule::in(['branch', 'restaurant'])],
        ]);

        if (array_key_exists('applies_to', $validated) || ! $partial) {
            $whole = ($validated['applies_to'] ?? 'branch') === 'restaurant';
            if ($whole && ! $this->holdsWholeRestaurant($request, $branch)) {
                throw DomainException::of(ErrorCode::Forbidden, [], __('Only someone who manages every branch can make an offer for the whole restaurant.'));
            }
            $validated['branch_id'] = $whole ? null : $branch->public_id;
        }
        unset($validated['applies_to']);

        return $validated;
    }

    private function offerFor(Request $request, Branch $branch, string $publicId): Offer
    {
        $offer = Offer::where('public_id', $publicId)->where('restaurant_id', $branch->getAttribute('restaurant_id'))->first();

        // Another branch's own offer is not this branch's to change.
        if ($offer === null || ($offer->getAttribute('branch_id') !== null && (int) $offer->getAttribute('branch_id') !== (int) $branch->getKey())) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        if ($offer->getAttribute('branch_id') === null && ! $this->holdsWholeRestaurant($request, $branch)) {
            throw DomainException::of(ErrorCode::Forbidden, [], __('Only someone who manages every branch can change an offer for the whole restaurant.'));
        }

        return $offer;
    }

    private function holdsWholeRestaurant(Request $request, Branch $branch): bool
    {
        $mine = $this->access->branchesFor($this->user($request))
            ->filter(fn (Branch $b): bool => (int) $b->getAttribute('restaurant_id') === (int) $branch->getAttribute('restaurant_id'))
            ->count();

        return $mine === Branch::where('restaurant_id', $branch->getAttribute('restaurant_id'))->count();
    }

    private function authorizeOffers(Request $request): void
    {
        if (! $this->user($request)->hasPermissionTo(Permission::OwnerMenuManage->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }
    }

    private function timezone(Branch $branch): string
    {
        return (string) ($branch->getAttribute('timezone') ?: 'Africa/Kinshasa');
    }
}
