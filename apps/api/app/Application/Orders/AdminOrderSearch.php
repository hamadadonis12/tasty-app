<?php

declare(strict_types=1);

namespace App\Application\Orders;

use App\Application\Cities\CityDirectory;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Orders\OrderStatus;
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
}
