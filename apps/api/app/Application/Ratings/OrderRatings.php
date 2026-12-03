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

    public function __construct(private readonly AuditLogger $audit) {}

    public function rate(Customer $customer, Order $order, int $restaurantScore, ?int $driverScore, ?string $comment): OrderRating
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

        $driverId = Delivery::where('order_id', $order->id)
            ->where('stage', DeliveryStage::Delivered->value)
            ->value('driver_id');

        if ($driverScore !== null && $driverId === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'driver_score' => [__('No driver delivered this order.')],
            ]);
        }

        $comment = $comment === null ? null : trim($comment);

        try {
            $rating = DB::transaction(function () use ($order, $customer, $driverId, $restaurantScore, $driverScore, $comment): OrderRating {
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
