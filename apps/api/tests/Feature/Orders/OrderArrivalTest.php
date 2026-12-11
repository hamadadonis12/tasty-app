<?php

declare(strict_types=1);

namespace Tests\Feature\Orders;

use App\Domain\Orders\OrderStatus;
use App\Http\Api\V1\Resources\CustomerOrderResource;
use App\Models\Delivery;
use App\Models\Order;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The arrival window on the customer's order card ("11:45 - 12:00") and the
 * "On time" / "Running late" word beside it (customer app HungerStation pass).
 */
final class OrderArrivalTest extends TestCase
{
    private function order(OrderStatus $status, ?string $eta, string $fulfilment = 'delivery'): Order
    {
        $order = new Order;
        $order->forceFill(['status' => $status, 'fulfilment' => $fulfilment]);

        $delivery = null;

        if ($eta !== null) {
            $delivery = new Delivery;
            $delivery->forceFill(['dropoff_eta_at' => CarbonImmutable::parse($eta)]);
        }

        $order->setRelation('delivery', $delivery);

        return $order;
    }

    #[Test]
    public function the_window_is_fifteen_minutes_on_five_minute_marks_around_the_estimate(): void
    {
        $arrival = CustomerOrderResource::arrival(
            $this->order(OrderStatus::PickedUp, '2026-12-11T11:52:30+00:00'),
            CarbonImmutable::parse('2026-12-11T11:30:00+00:00'),
        );

        $this->assertNotNull($arrival);
        $this->assertSame('2026-12-11T11:45:00+00:00', $arrival['from']);
        $this->assertSame('2026-12-11T12:00:00+00:00', $arrival['to']);
        $this->assertSame('on_time', $arrival['status']);
    }

    #[Test]
    public function past_the_end_of_the_window_it_is_running_late(): void
    {
        $arrival = CustomerOrderResource::arrival(
            $this->order(OrderStatus::PickedUp, '2026-12-11T11:52:00+00:00'),
            CarbonImmutable::parse('2026-12-11T12:01:00+00:00'),
        );

        $this->assertSame('late', $arrival['status'] ?? null);
    }

    #[Test]
    public function no_estimate_means_no_window_rather_than_an_invented_one(): void
    {
        $this->assertNull(CustomerOrderResource::arrival($this->order(OrderStatus::Preparing, null)));
    }

    #[Test]
    public function a_finished_order_or_a_pickup_has_no_window(): void
    {
        $this->assertNull(CustomerOrderResource::arrival($this->order(OrderStatus::Delivered, '2026-12-11T11:52:00+00:00')));
        $this->assertNull(CustomerOrderResource::arrival($this->order(OrderStatus::Ready, '2026-12-11T11:52:00+00:00', 'pickup')));
    }
}
