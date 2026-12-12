<?php

declare(strict_types=1);

namespace App\Application\Ratings;

use App\Application\Audit\AuditLogger;
use App\Application\Customers\CatalogueCache;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use App\Models\OrderRating;
use App\Models\Restaurant;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Ratings from customers after a delivered order (audit G-111).
 *
 * One per order - the database refuses a second - covering the restaurant
 * and, when a driver carried it, the driver. The comment is the customer's
 * own words, kept as written. A moderator can hide a rating; a hidden one
 * counts for nothing. Averages are recomputed from the published ratings each
 * time, so they can always be explained.
 */
final class OrderRatings
{
    /** How long after delivery an order can still be rated. */
    public const WINDOW_DAYS = 14;

    /** Codes a moderator chooses from when hiding a rating. */
    public const MODERATION_CODES = ['abusive', 'personal_information', 'not_about_order', 'spam', 'other'];

    /**
     * Quick tags for the food and the restaurant, tapped after delivery
     * (package "After ordering", item 3). A code and whether it is praise;
     * the words are chosen when shown (tagLabel).
     */
    public const RESTAURANT_TAGS = [
        'tasty' => true,
        'hot' => true,
        'well_packed' => true,
        'good_portions' => true,
        'good_value' => true,
        'cold' => false,
        'small_portions' => false,
        'badly_packed' => false,
        'not_as_described' => false,
    ];

    /** Quick tags for the driver. */
    public const DRIVER_TAGS = [
        'friendly' => true,
        'fast' => true,
        'careful' => true,
        'followed_instructions' => true,
        'late' => false,
        'impolite' => false,
        'food_damaged' => false,
        'did_not_follow_instructions' => false,
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  list<string>  $restaurantTags
     * @param  list<string>  $driverTags
     */
    public function rate(Customer $customer, Order $order, int $restaurantScore, ?int $driverScore, ?string $comment, array $restaurantTags = [], array $driverTags = []): OrderRating
    {
        if ((int) $order->customer_id !== (int) $customer->id) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        if ($order->status !== OrderStatus::Delivered) {
            throw DomainException::of(ErrorCode::RatingNotAllowed, ['reason' => 'not_delivered']);
        }

        $deliveredAt = $order->getAttribute('delivered_at');
        if ($deliveredAt instanceof \DateTimeInterface && $deliveredAt < now()->subDays(self::WINDOW_DAYS)) {
            throw DomainException::of(ErrorCode::RatingNotAllowed, ['reason' => 'too_late'],
                __('Orders can be rated for :days days after delivery.', ['days' => self::WINDOW_DAYS]));
        }

        $driverId = $this->deliveredBy($order);

        if ($driverScore !== null && $driverId === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'driver_score' => [__('No driver delivered this order.')],
            ]);
        }

        if ($driverTags !== [] && $driverId === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'driver_tags' => [__('No driver delivered this order.')],
            ]);
        }

        $comment = $comment === null ? null : trim($comment);
        $restaurantTags = self::knownTags($restaurantTags, self::RESTAURANT_TAGS);
        $driverTags = self::knownTags($driverTags, self::DRIVER_TAGS);

        try {
            $rating = DB::transaction(function () use ($order, $customer, $driverId, $restaurantScore, $driverScore, $comment, $restaurantTags, $driverTags): OrderRating {
                $branch = Branch::withTrashed()->findOrFail($order->branch_id);

                $rating = OrderRating::create([
                    'order_id' => $order->id,
                    'customer_id' => $customer->id,
                    'restaurant_id' => $branch->restaurant_id,
                    'branch_id' => $branch->id,
                    'driver_id' => $driverId,
                    'restaurant_score' => $restaurantScore,
                    'driver_score' => $driverScore,
                    'comment' => $comment === '' ? null : $comment,
                    'restaurant_tags' => $restaurantTags === [] ? null : $restaurantTags,
                    'driver_tags' => $driverTags === [] ? null : $driverTags,
                    'status' => 'published',
                ]);

                $this->refresh((int) $branch->restaurant_id, $driverId === null ? null : (int) $driverId);

                return $rating;
            });
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) === '23505') {
                throw DomainException::of(ErrorCode::RatingNotAllowed, ['reason' => 'already_rated'],
                    __('You have already rated this order.'));
            }

            throw $e;
        }

        app(CatalogueCache::class)->bump();

        return $rating;
    }

    /** The driver who delivered the order, or null (a pickup, or none). */
    public function deliveredBy(Order $order): ?int
    {
        $id = Delivery::where('order_id', $order->id)
            ->where('stage', DeliveryStage::Delivered->value)
            ->value('driver_id');

        return $id === null ? null : (int) $id;
    }

    /**
     * Hide or restore a rating.
     */
    public function moderate(OrderRating $rating, string $status, ?string $code, User $moderator): OrderRating
    {
        return DB::transaction(function () use ($rating, $status, $code, $moderator): OrderRating {
            $before = ['status' => $rating->getAttribute('status'), 'moderation_code' => $rating->getAttribute('moderation_code')];

            $rating->forceFill([
                'status' => $status,
                'moderation_code' => $status === 'hidden' ? $code : null,
                'moderated_by' => $moderator->id,
                'moderated_at' => now(),
            ])->save();

            $driverId = $rating->getAttribute('driver_id');
            $this->refresh((int) $rating->getAttribute('restaurant_id'), $driverId === null ? null : (int) $driverId);

            $this->audit->record('rating.moderated', $rating, $moderator, $code, $before, [
                'status' => $status, 'moderation_code' => $rating->getAttribute('moderation_code'),
            ]);

            DB::afterCommit(fn () => app(CatalogueCache::class)->bump());

            return $rating;
        });
    }

    /** Recompute the averages from the published ratings. */
    public function refresh(int $restaurantId, ?int $driverId): void
    {
        $r = OrderRating::where('restaurant_id', $restaurantId)->where('status', 'published')
            ->selectRaw('count(*) as n, coalesce(sum(restaurant_score), 0) as total')->toBase()->first();
        Restaurant::withTrashed()->whereKey($restaurantId)->update([
            'rating_count' => (int) ($r->n ?? 0),
            'rating_total' => (int) ($r->total ?? 0),
        ]);

        if ($driverId !== null) {
            $d = OrderRating::where('driver_id', $driverId)->where('status', 'published')->whereNotNull('driver_score')
                ->selectRaw('count(*) as n, coalesce(sum(driver_score), 0) as total')->toBase()->first();
            Driver::whereKey($driverId)->update([
                'rating_count' => (int) ($d->n ?? 0),
                'rating_total' => (int) ($d->total ?? 0),
            ]);
        }
    }

    /**
     * The tags offered, with their words in the reader's language, for the
     * rating screen.
     *
     * @return array{restaurant: list<array{code: string, label: string, positive: bool}>, driver: list<array{code: string, label: string, positive: bool}>}
     */
    public static function tagChoices(): array
    {
        $list = fn (array $tags): array => array_map(
            fn (string $code): array => ['code' => $code, 'label' => self::tagLabel($code), 'positive' => (bool) $tags[$code]],
            array_keys($tags),
        );

        return ['restaurant' => $list(self::RESTAURANT_TAGS), 'driver' => $list(self::DRIVER_TAGS)];
    }

    public static function tagLabel(string $code): string
    {
        return match ($code) {
            'tasty' => __('Tasty'),
            'hot' => __('Arrived hot'),
            'well_packed' => __('Well packed'),
            'good_portions' => __('Good portions'),
            'good_value' => __('Good value'),
            'cold' => __('Arrived cold'),
            'small_portions' => __('Small portions'),
            'badly_packed' => __('Badly packed'),
            'not_as_described' => __('Not as described'),
            'friendly' => __('Friendly'),
            'fast' => __('Fast'),
            'careful' => __('Careful with the food'),
            'followed_instructions' => __('Followed my instructions'),
            'late' => __('Late'),
            'impolite' => __('Impolite'),
            'food_damaged' => __('Food damaged'),
            'did_not_follow_instructions' => __('Did not follow my instructions'),
            default => $code,
        };
    }

    /**
     * Only codes from the list, each once, in the list's order.
     *
     * @param  list<string>  $given
     * @param  array<string, bool>  $known
     * @return list<string>
     */
    private static function knownTags(array $given, array $known): array
    {
        return array_values(array_filter(array_keys($known), fn (string $code): bool => in_array($code, $given, true)));
    }

    /**
     * An average with its count, as the apps show it. Null when nobody has
     * rated yet - never a made-up figure.
     *
     * @return array{average: ?float, count: int}
     */
    public static function summary(int $count, int $total): array
    {
        return [
            'average' => $count > 0 ? round($total / $count, 1) : null,
            'count' => $count,
        ];
    }
}
