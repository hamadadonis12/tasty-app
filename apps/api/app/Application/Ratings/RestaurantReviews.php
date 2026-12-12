<?php

declare(strict_types=1);

namespace App\Application\Ratings;

use App\Domain\Ratings\ReviewerNames;
use App\Models\OrderRating;
use App\Models\Restaurant;

/**
 * What customers said about a restaurant, for its Reviews tab
 * (HungerStation plan R6).
 *
 * Only published ratings: one a moderator hid (OrderRatings::moderate)
 * neither counts nor shows. The average and count are the restaurant's
 * running totals, the same figures as the restaurant row. Each comment
 * names its writer as "Amani K." (ReviewerNames) with the date, and carries
 * no id of any kind - not the customer's, not the order's, not the rating's.
 */
final class RestaurantReviews
{
    /** The newest comments shown. */
    public const COMMENTS = 20;

    public function __construct(private readonly ReviewerNames $names) {}

    /**
     * @return array{average: ?float, count: int, comments: list<array{author: ?string, score: int, comment: string, created_at: ?string}>}
     */
    public function for(Restaurant $restaurant): array
    {
        $ratings = OrderRating::query()
            ->where('restaurant_id', $restaurant->getKey())
            ->where('status', 'published')
            ->whereNotNull('comment')
            ->where('comment', '<>', '')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(self::COMMENTS)
            ->get(['id', 'customer_id', 'restaurant_score', 'comment', 'created_at']);

        $names = $this->names->shortNames(
            $ratings->map(fn (OrderRating $r): int => (int) $r->getAttribute('customer_id'))->unique()->values()->all(),
        );

        return OrderRatings::summary((int) $restaurant->getAttribute('rating_count'), (int) $restaurant->getAttribute('rating_total')) + [
            'comments' => $ratings->map(fn (OrderRating $r): array => [
                'author' => $names[(int) $r->getAttribute('customer_id')] ?? null,
                'score' => (int) $r->getAttribute('restaurant_score'),
                'comment' => (string) $r->getAttribute('comment'),
                'created_at' => $r->getAttribute('created_at')?->toIso8601String(),
            ])->values()->all(),
        ];
    }
}
