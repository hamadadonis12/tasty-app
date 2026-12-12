<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Promotions\OfferService;
use App\Domain\Accounts\Permission;
use App\Domain\Promotions\OfferReview;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Resources\RestaurantOfferPresenter;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Offer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Restaurant offers, for administrators: whether new offers wait for
 * approval, the list of offers (waiting ones first), and approving or
 * rejecting one.
 */
final class OfferReviewController extends Controller
{
    use RequiresPermission;

    public function __construct(private readonly OfferService $offers) {}

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPromotionManage);
        $validated = $request->validate([
            'review' => ['nullable', Rule::in(['approved', 'pending', 'rejected'])],
        ]);

        $offers = Offer::query()
            ->when(isset($validated['review']), fn ($q) => $q->where('review_status', $validated['review']))
            ->with(['restaurant:id,public_id,name', 'branch'])
            ->orderByRaw("case review_status when 'pending' then 0 else 1 end")
            ->orderByDesc('id')
            ->paginate(25);

        $offers->setCollection($offers->getCollection()->map(fn (Offer $o): array => RestaurantOfferPresenter::forOwner($o, 'Africa/Kinshasa') + [
            'restaurant' => ['id' => $o->getRelationValue('restaurant')?->getAttribute('public_id'), 'name' => $o->getRelationValue('restaurant')?->getAttribute('name')],
        ]));

        return ApiResponse::paginated($offers, meta: $this->offers->settings());
    }

    public function review(Request $request, string $offer): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPromotionManage);
        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approve', 'reject'])],
            'note' => ['required_if:decision,reject', 'nullable', 'string', 'max:500'],
        ]);

        $record = Offer::where('public_id', $offer)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        $reviewed = $this->offers->review($record, $validated['decision'] === 'approve', $validated['note'] ?? null, $request->user());

        return ApiResponse::data([
            'id' => $reviewed->getAttribute('public_id'),
            'review_status' => $reviewed->getAttribute('review_status') instanceof OfferReview ? $reviewed->getAttribute('review_status')->value : null,
        ]);
    }

    public function settings(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPromotionManage);

        return ApiResponse::data($this->offers->settings());
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPromotionManage);
        $validated = $request->validate(['require_approval' => ['required', 'boolean']]);

        return ApiResponse::data($this->offers->changeSettings((bool) $validated['require_approval'], $request->user()));
    }
}
