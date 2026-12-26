<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Cities\CityDirectory;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderPaymentMethod;
use App\Domain\Orders\OrderStatus;
use App\Models\DeliveryZone;
use App\Models\Order;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The administrators' order search (audit NF-135), in one place.
 *
 * The orders page and the orders download (tracker G-129) read the same
 * filters through here, so a file always holds exactly the orders the page
 * showed - not a near copy that drifts when one of them changes.
 */
final class AdminOrderSearch
{
    /** The orders page's views: live, late, waiting for a driver, cancelled, with a refund. */
    public const VIEWS = ['live', 'late', 'no_driver', 'cancelled', 'refunds'];

    /** The live map's thresholds (LiveOperationsBoard, Delivery): kept equal by a test. */
    public const NO_DRIVER_AFTER_MINUTES = 10;

    public const STUCK_AFTER_MINUTES = 15;

    /** Order statuses still in progress. */
    public const LIVE = ['placed', 'accepted', 'preparing', 'ready', 'dispatched', 'picked_up'];

    public function __construct(private readonly CityDirectory $cities) {}

    /** @return array<string, array<int, string>> */
    public static function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'in:'.implode(',', array_map(fn (OrderStatus $s) => $s->value, OrderStatus::cases()))],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            // One customer's orders, for the customer page (G-129).
            'customer_id' => ['nullable', 'uuid'],
            // The orders page's views and filters (portal redesign, Dec 2026).
            'view' => ['nullable', 'in:'.implode(',', self::VIEWS)],
            'zone' => ['nullable', 'uuid'],
            'restaurant' => ['nullable', 'uuid'],
            'payment' => ['nullable', 'in:'.implode(',', array_map(fn (OrderPaymentMethod $m) => $m->value, OrderPaymentMethod::cases()))],
        ];
    }

    /**
     * Unordered; the caller orders and pages.
     *
     * @param  array<string, mixed>  $filters  validated against rules()
     * @return Builder<Order>
     */
    public function query(array $filters, ?string $connection = null): Builder
    {
        $query = Order::on($connection);

        $term = trim((string) ($filters['q'] ?? ''));
        if ($term !== '') {
            $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
            $phone = null;
            try {
                $phone = PhoneNumber::parse($term)->e164;
            } catch (\Throwable) {
                // Not a phone number; the other matches still apply.
            }

            $query->where(fn ($q) => $q
                ->where('reference', 'ilike', $like)
                ->orWhereHas('customer', fn ($c) => $c
                    ->where('name', 'ilike', $like)
                    ->when($phone !== null, fn ($c) => $c->orWhere(fn ($n) => $n->wherePhone($phone)))));
        }

        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        if (isset($filters['view'])) {
            self::view($query, (string) $filters['view']);
        }
        if (isset($filters['zone'])) {
            $query->whereHas('branch', fn ($b) => $b->whereIn('delivery_zone_id', DeliveryZone::query()->where('public_id', $filters['zone'])->select('id')));
        }
        if (isset($filters['restaurant'])) {
            $query->whereHas('branch.restaurant', fn ($r) => $r->where('public_id', $filters['restaurant']));
        }
        if (isset($filters['payment'])) {
            $query->where('payment_method', $filters['payment']);
        }

        if (isset($filters['customer_id'])) {
            $query->whereHas('customer', fn ($c) => $c->where('public_id', $filters['customer_id']));
        }

        // Days on the default city's clock, like the dashboard's "today"
        // across all cities (audit G-117).
        $tz = $this->cities->timezone(null);
        if (isset($filters['from'])) {
            $query->where('created_at', '>=', Carbon::parse((string) $filters['from'], $tz)->startOfDay()->utc());
        }
        if (isset($filters['to'])) {
            $query->where('created_at', '<', Carbon::parse((string) $filters['to'], $tz)->addDay()->startOfDay()->utc());
        }

        return $query;
    }

    /**
     * One of the orders page's views. "Late" follows the live map's rules
     * closely: past the end of the arrival window (about ten minutes after
     * the estimate), waiting for a driver for ten minutes, or a delivery
     * that has not moved for fifteen.
     *
     * @param  Builder<Order>  $query
     */
    public static function view(Builder $query, string $view): void
    {
        $now = now();
        $noDriver = fn ($d) => $d->where('stage', DeliveryStage::OfferPending->value);

        match ($view) {
            'live' => $query->whereIn('status', self::LIVE),
            'late' => $query->whereIn('status', self::LIVE)->whereHas('deliveries', fn ($d) => $d
                ->whereNotIn('stage', [DeliveryStage::Delivered->value, DeliveryStage::Cancelled->value, DeliveryStage::Reassigned->value])
                ->where(fn ($w) => $w
                    ->where('dropoff_eta_at', '<', $now->copy()->subMinutes(10))
                    ->orWhere(fn ($o) => $o->where('stage', DeliveryStage::OfferPending->value)
                        ->where('created_at', '<', $now->copy()->subMinutes(self::NO_DRIVER_AFTER_MINUTES)))
                    ->orWhere('updated_at', '<', $now->copy()->subMinutes(self::STUCK_AFTER_MINUTES)))),
            'no_driver' => $query->whereIn('status', self::LIVE)->whereHas('deliveries', $noDriver),
            'cancelled' => $query->where('status', OrderStatus::Cancelled->value),
            'refunds' => $query->whereHas('payments', fn ($p) => $p->whereNotNull('refund_required_at')),
            default => null,
        };
    }
}
