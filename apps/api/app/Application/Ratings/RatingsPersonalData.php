<?php

declare(strict_types=1);

namespace App\Application\Ratings;

use App\Application\Privacy\PersonalDataSection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The ratings and comments this customer left, for "Download my data"
 * (staging QA Q2).
 */
final class RatingsPersonalData implements PersonalDataSection
{
    public function key(): string
    {
        return 'ratings';
    }

    /** @return list<array{restaurant: string|null, restaurant_score: int, driver_score: int|null, comment: string|null, at: string|null}> */
    public function export(int $userId, ?int $customerId): array
    {
        if ($customerId === null) {
            return [];
        }

        return DB::table('order_ratings')
            ->leftJoin('restaurants', 'restaurants.id', '=', 'order_ratings.restaurant_id')
            ->where('order_ratings.customer_id', $customerId)
            ->orderBy('order_ratings.id')
            ->get(['restaurants.name', 'order_ratings.restaurant_score', 'order_ratings.driver_score', 'order_ratings.comment', 'order_ratings.created_at'])
            ->map(fn (object $row): array => [
                'restaurant' => $row->name === null ? null : (string) $row->name,
                'restaurant_score' => (int) $row->restaurant_score,
                'driver_score' => $row->driver_score === null ? null : (int) $row->driver_score,
                'comment' => $row->comment === null ? null : (string) $row->comment,
                'at' => $row->created_at === null ? null : Carbon::parse((string) $row->created_at)->toIso8601String(),
            ])->values()->all();
    }
}
