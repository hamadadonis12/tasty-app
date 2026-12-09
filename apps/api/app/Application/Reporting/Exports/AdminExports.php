<?php

declare(strict_types=1);

namespace App\Application\Reporting\Exports;

use App\Application\Cities\CityDirectory;
use App\Application\Customers\CustomerDirectory;
use App\Application\Deliveries\AdminDeliverySearch;
use App\Application\Drivers\AdminDriverSearch;
use App\Application\Orders\AdminOrderSearch;
use App\Application\Restaurants\AdminRestaurantSearch;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\CancellationReason;
use App\Models\Customer;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\Order;
use App\Models\Restaurant;
use App\Support\SystemText;
use BackedEnum;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use InvalidArgumentException;

/**
 * The admin lists as files (tracker G-129).
 *
 * Each list is filtered by the same code as its page (the *Search classes of
 * the module that owns it), so a download holds exactly what the page
 * showed, every page of it. Rows are read in batches of BATCH by id and
 * written straight out: a year of orders never sits in memory.
 *
 * Times are on the default city's clock, like the lists' day filters
 * (audit G-117); the column headings say so.
 *
 * Customers' phone numbers and emails (the orders and customers lists) are
 * left out unless the download asks for them (`contacts`) and the reader
 * may have them (NF-169; ExportController checks).
 */
final class AdminExports
{
    public const KINDS = ['orders', 'deliveries', 'drivers', 'restaurants', 'customers'];

    /** Lists that can carry customers' phone numbers and emails. */
    public const WITH_CUSTOMER_CONTACTS = ['orders', 'customers'];

    /** Lists that grow every day must be asked for a period, at most this long. */
    public const MAX_DAYS = 92;

    /** Lists whose period may be left open, and the longest one asked for. */
    public const MAX_DAYS_OPTIONAL = 366;

    private const BATCH = 500;

    private string $tz;

    public function __construct(
        private readonly CityDirectory $cities,
        private readonly AdminOrderSearch $orders,
        private readonly AdminDeliverySearch $deliveries,
        private readonly AdminDriverSearch $drivers,
        private readonly AdminRestaurantSearch $restaurants,
        private readonly CustomerDirectory $customers,
    ) {
        $this->tz = $this->cities->timezone(null);
    }

    /**
     * The filters each list accepts (its page's own rules) and the file's options.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function rules(string $kind): array
    {
        $own = match ($kind) {
            'orders' => AdminOrderSearch::rules(),
            'deliveries' => AdminDeliverySearch::rules(),
            'drivers' => AdminDriverSearch::rules(),
            'restaurants' => AdminRestaurantSearch::rules(),
            'customers' => CustomerDirectory::rules(),
            default => throw new InvalidArgumentException("No such list: {$kind}"),
        };

        // A period is required where the list grows without end.
        if (self::needsPeriod($kind)) {
            $own['from'] = ['required', 'date_format:Y-m-d'];
            $own['to'] = ['required', 'date_format:Y-m-d', 'after_or_equal:from'];
        }

        if (self::hasCustomerContacts($kind)) {
            // Customers' phone numbers (and emails), only when asked for.
            $own['contacts'] = ['nullable', 'boolean'];
        }

        return $own + ['separator' => ['nullable', 'in:comma,semicolon']];
    }

    public static function hasCustomerContacts(string $kind): bool
    {
        return in_array($kind, self::WITH_CUSTOMER_CONTACTS, true);
    }

    public static function needsPeriod(string $kind): bool
    {
        return in_array($kind, ['orders', 'deliveries'], true);
    }

    /** Days in the asked period, counting both ends, or null when open. */
    public static function periodDays(array $filters): ?int
    {
        if (! isset($filters['from'], $filters['to'])) {
            return null;
        }

        return (int) CarbonImmutable::parse((string) $filters['from'])->diffInDays(CarbonImmutable::parse((string) $filters['to'])) + 1;
    }

    /**
     * Write the whole list.
     *
     * @param  array<string, mixed>  $filters  validated against rules(), without `contacts` and `separator`
     * @param  bool  $contacts  with customers' phone numbers and emails
     * @return int rows written
     */
    public function write(string $kind, array $filters, CsvFile $file, ?string $connection = null, bool $contacts = false): int
    {
        $file->row($this->headings($kind, $contacts));

        $query = $this->query($kind, $filters, $connection);
        $rows = 0;

        foreach ($query->lazyById(self::BATCH, $query->getModel()->getQualifiedKeyName(), $query->getModel()->getKeyName()) as $model) {
            $file->row($this->cells($kind, $model, $file, $contacts));

            if (++$rows % self::BATCH === 0) {
                $file->flush();
            }
        }

        $file->flush();

        return $rows;
    }

    /** @return Builder<Order>|Builder<Delivery>|Builder<Driver>|Builder<Restaurant>|Builder<Customer> */
    private function query(string $kind, array $filters, ?string $connection): Builder
    {
        return match ($kind) {
            'orders' => $this->orders->query($filters, $connection)->with(['branch.restaurant', 'customer'])->withCount('items'),
            'deliveries' => $this->deliveries->query($filters, $connection)->with(['order.branch.restaurant', 'driver.user', 'driver.activeVehicle']),
            'drivers' => $this->drivers->query($filters, $connection)->with(['user', 'activeVehicle', 'city']),
            'restaurants' => $this->restaurants->query($filters, $connection)->with(['city'])->withCount('branches'),
            'customers' => $this->customers->query($filters, $connection)->with(['user'])->withCount('orders'),
            default => throw new InvalidArgumentException("No such list: {$kind}"),
        };
    }

    /** @return list<string> */
    private function headings(string $kind, bool $contacts): array
    {
        $at = fn (string $what): string => __(':what (:zone time)', ['what' => $what, 'zone' => $this->tz]);

        return match ($kind) {
            'orders' => [
                __('Reference'), __('Status'), $at(__('Placed')), __('Restaurant'), __('Branch'), __('Customer'),
                ...($contacts ? [__('Customer phone')] : []),
                __('Items'), __('Delivery or pickup'), __('Payment method'), __('Food'),
                __('Delivery fee'), __('Discount'), __('Tax'), __('Total'), __('Currency'), $at(__('Delivered')),
                $at(__('Cancelled')), __('Why it was cancelled'),
            ],
            'deliveries' => [
                __('Order'), __('Stage'), __('Restaurant'), __('Branch'), __('Driver'), __('Vehicle'), $at(__('Created')),
                $at(__('Driver assigned')), $at(__('Picked up')), $at(__('Delivered')), $at(__('Cancelled')),
                __('Driver pay'), __('Currency'), __('Why it was cancelled'), $at(__('Driver asked for help')),
            ],
            'drivers' => [
                __('Name'), __('Phone'), __('City'), __('Documents check'), __('Availability'), __('Vehicle'),
                $at(__('Joined')), $at(__('Last online')), __('Ratings'), __('Average rating'),
            ],
            'restaurants' => [
                __('Name'), __('Status'), __('City'), __('Currency'), __('Cuisine'), __('Branches'), $at(__('Joined')),
                __('Ratings'), __('Average rating'),
            ],
            'customers' => [
                __('Name'),
                ...($contacts ? [__('Phone'), __('Email')] : []),
                __('Account'), __('Phone confirmed'), __('Wants offers'),
                __('Orders'), $at(__('Joined')),
            ],
            default => throw new InvalidArgumentException("No such list: {$kind}"),
        };
    }

    /** @return list<string|int|float|bool|null> */
    private function cells(string $kind, Model $m, CsvFile $file, bool $contacts): array
    {
        return match ($kind) {
            'orders' => $this->orderCells($m, $file, $contacts),
            'deliveries' => $this->deliveryCells($m, $file),
            'drivers' => $this->driverCells($m),
            'restaurants' => $this->restaurantCells($m),
            'customers' => $this->customerCells($m, $contacts),
            default => throw new InvalidArgumentException("No such list: {$kind}"),
        };
    }

    /** @return list<string|int|float|bool|null> */
    private function orderCells(Model $order, CsvFile $file, bool $contacts): array
    {
        assert($order instanceof Order);
        $branch = $order->getRelationValue('branch');
        $restaurant = $branch instanceof Model ? $branch->getRelationValue('restaurant') : null;
        $customer = $order->getRelationValue('customer');
        $code = $order->getAttribute('cancellation_code');

        return [
            (string) $order->getAttribute('reference'),
            $order->status->label(),
            $this->time($order->getAttribute('created_at')),
            $restaurant instanceof Model ? (string) $restaurant->getAttribute('name') : $order->getAttribute('restaurant_name'),
            $branch instanceof Model ? (string) $branch->getAttribute('name') : $order->getAttribute('branch_name'),
            $customer instanceof Model ? $customer->getAttribute('name') : null,
            ...($contacts ? [$customer instanceof Model ? $customer->getAttribute('phone') : null] : []),
            (int) $order->getAttribute('items_count'),
            $order->getAttribute('fulfilment') === 'pickup' ? __('Pickup') : __('Delivery'),
            (string) $order->paymentMethod()->value,
            $file->money((int) $order->getAttribute('subtotal_centimes')),
            $file->money((int) $order->getAttribute('delivery_fee_centimes')),
            $file->money((int) $order->getAttribute('discount_centimes') + (int) $order->getAttribute('code_discount_centimes')),
            $file->money((int) $order->getAttribute('tax_centimes')),
            $file->money((int) $order->getAttribute('total_centimes')),
            (string) ($order->getAttribute('currency') ?? 'CDF'),
            $this->time($order->getAttribute('delivered_at')),
            $this->time($order->getAttribute('cancelled_at')),
            // The staff wording, as on the business figures page (review L3).
            $code !== null
                ? (CancellationReason::tryFrom((string) $code)?->label() ?? __('No reason recorded'))
                : SystemText::render($order->getAttribute('cancellation_reason')),
        ];
    }

    /** @return list<string|int|float|bool|null> */
    private function deliveryCells(Model $delivery, CsvFile $file): array
    {
        assert($delivery instanceof Delivery);
        $order = $delivery->getRelationValue('order');
        $branch = $order instanceof Model ? $order->getRelationValue('branch') : null;
        $restaurant = $branch instanceof Model ? $branch->getRelationValue('restaurant') : null;
        $driver = $delivery->getRelationValue('driver');
        $vehicle = $driver instanceof Model ? $driver->getRelationValue('activeVehicle') : null;
        $type = $vehicle instanceof Model ? $vehicle->getAttribute('type') : null;

        return [
            $order instanceof Model ? (string) $order->getAttribute('reference') : null,
            $delivery->getAttribute('stage') instanceof DeliveryStage ? $delivery->getAttribute('stage')->label() : self::value($delivery->getAttribute('stage')),
            $restaurant instanceof Model ? (string) $restaurant->getAttribute('name') : null,
            $branch instanceof Model ? (string) $branch->getAttribute('name') : null,
            $driver instanceof Model ? $driver->getRelationValue('user')?->getAttribute('name') : null,
            $type instanceof BackedEnum && method_exists($type, 'label') ? $type->label() : null,
            $this->time($delivery->getAttribute('created_at')),
            $this->time($delivery->getAttribute('assigned_at')),
            $this->time($delivery->getAttribute('picked_up_at')),
            $this->time($delivery->getAttribute('delivered_at')),
            $this->time($delivery->getAttribute('cancelled_at')),
            $file->money((int) $delivery->getAttribute('payout_centimes')),
            (string) ($delivery->getAttribute('payout_currency') ?? 'CDF'),
            SystemText::render($delivery->getAttribute('cancellation_reason')),
            $this->time($delivery->getAttribute('help_requested_at')),
        ];
    }

    /** @return list<string|int|float|bool|null> */
    private function driverCells(Model $driver): array
    {
        assert($driver instanceof Driver);
        $user = $driver->getRelationValue('user');
        $vehicle = $driver->getRelationValue('activeVehicle');
        $type = $vehicle instanceof Model ? $vehicle->getAttribute('type') : null;
        $count = (int) $driver->getAttribute('rating_count');

        return [
            $user instanceof Model ? (string) $user->getAttribute('name') : null,
            $user instanceof Model ? $user->getAttribute('phone') : null,
            $driver->getRelationValue('city')?->getAttribute('name'),
            self::value($driver->getAttribute('kyc_status')),
            self::value($driver->getAttribute('availability')),
            $type instanceof BackedEnum && method_exists($type, 'label') ? $type->label() : null,
            $this->time($driver->getAttribute('created_at')),
            $this->time($driver->getAttribute('last_online_at')),
            $count,
            $count > 0 ? round((int) $driver->getAttribute('rating_total') / $count, 1) : null,
        ];
    }

    /** @return list<string|int|float|bool|null> */
    private function restaurantCells(Model $restaurant): array
    {
        assert($restaurant instanceof Restaurant);
        $count = (int) $restaurant->getAttribute('rating_count');

        return [
            (string) $restaurant->getAttribute('name'),
            self::value($restaurant->getAttribute('status')),
            $restaurant->getRelationValue('city')?->getAttribute('name'),
            (string) $restaurant->getAttribute('currency'),
            $restaurant->getAttribute('cuisine'),
            (int) $restaurant->getAttribute('branches_count'),
            $this->time($restaurant->getAttribute('created_at')),
            $count,
            $count > 0 ? round((int) $restaurant->getAttribute('rating_total') / $count, 1) : null,
        ];
    }

    /** @return list<string|int|float|bool|null> */
    private function customerCells(Model $customer, bool $contacts): array
    {
        assert($customer instanceof Customer);
        $user = $customer->getRelationValue('user');

        return [
            (string) $customer->getAttribute('name'),
            ...($contacts ? [$customer->getAttribute('phone'), $customer->getAttribute('email')] : []),
            match (true) {
                // Deleted by the customer, not suspended by support (NF-166).
                $user === null, $user->isDeleted() => __('Deleted'),
                $user->isSuspended() => __('Suspended'),
                default => __('Active'),
            },
            $customer->getAttribute('phone_verified_at') !== null,
            (bool) $customer->getAttribute('notify_offers'),
            (int) $customer->getAttribute('orders_count'),
            $this->time($customer->getAttribute('created_at')),
        ];
    }

    private function time(mixed $value): ?string
    {
        return $value instanceof DateTimeInterface
            ? Carbon::instance($value)->setTimezone($this->tz)->format('Y-m-d H:i')
            : null;
    }

    private static function value(mixed $value): ?string
    {
        return $value instanceof BackedEnum ? (string) $value->value : ($value === null ? null : (string) $value);
    }
}
