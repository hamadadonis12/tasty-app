<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Ratings\OrderRatings;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\OrderRating;
use App\Models\Restaurant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A restaurant's published reviews with its replies, for customers
 * (restaurant portal, "Reviews").
 *
 * Only reviews with words in them; no customer name, order or driver: a
 * review is about the food, and its writer stays anonymous.
 */
final class ReviewController extends Controller
{
    public function index(Request $request, string $restaurant): JsonResponse
    {
        $model = Restaurant::where('public_id', $restaurant)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $reviews = OrderRating::where('restaurant_id', $model->getKey())
            ->where('status', 'published')
            ->whereNotNull('comment')
            ->with('branch:id,name')
            ->orderByDesc('id')
            ->paginate(20);

        $reviews->setCollection($reviews->getCollection()->map(fn (OrderRating $r): array => [
            'id' => $r->getAttribute('public_id'),
            'branch' => $r->getRelationValue('branch')?->getAttribute('name'),
            'score' => (int) $r->getAttribute('restaurant_score'),
            'comment' => $r->getAttribute('comment'),
            'created_at' => $r->getAttribute('created_at')?->toIso8601String(),
            'reply' => $r->getAttribute('reply'),
            'replied_at' => $r->getAttribute('replied_at')?->toIso8601String(),
        ]));

        return ApiResponse::paginated($reviews, meta: [
            'summary' => OrderRatings::summary((int) $model->getAttribute('rating_count'), (int) $model->getAttribute('rating_total')),
        ]);
    }
}
