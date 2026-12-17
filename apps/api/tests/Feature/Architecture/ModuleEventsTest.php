<?php

declare(strict_types=1);

namespace Tests\Feature\Architecture;

use App\Application\Deliveries\DeliveriesFollowOrder;
use App\Application\Dispatch\DispatchService;
use App\Application\Growth\PlusBenefits;
use App\Application\Orders\OrderStateMachine;
use App\Application\Payments\PaymentsFollowOrder;
use App\Application\Risk\PromoLimits;
use App\Application\Wallet\WalletFollowsOrder;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\OrderStatus;
use App\Events\ModuleEvent;
use App\Events\OrderCancelled;
use App\Models\Branch;
use App\Models\Driver;
use App\Models\Order;
use App\Providers\ModuleListeners;
use BackedEnum;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use ReflectionClass;
use ReflectionNamedType;
use RuntimeException;
use Tests\TestCase;

/**
 * The events modules send each other in place of direct calls (tracker
 * G-181, G-97; App\Providers\ModuleListeners).
 *
 * What the switch from calls to events must not lose: every event is heard,
 * by the listeners listed and only those, in the listed order; the events
 * carry plain values (the shape they keep when a module moves out); and the
 * listeners run inside the sender's transaction, so a failing listener
 * undoes the sender's change as the direct call did.
 */
final class ModuleEventsTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<class-string> */
    private static function moduleEvents(): array
    {
        $found = [];
        foreach (glob(dirname(__DIR__, 3).'/app/Events/*.php') ?: [] as $file) {
            $class = 'App\\Events\\'.basename($file, '.php');
            if (class_exists($class) && is_subclass_of($class, ModuleEvent::class)) {
                $found[] = $class;
            }
        }

        return $found;
    }

    #[Test]
    public function every_module_event_has_a_listener(): void
    {
        $this->assertNotEmpty(self::moduleEvents());

        foreach (self::moduleEvents() as $event) {
            $this->assertArrayHasKey($event, ModuleListeners::LISTENERS, "{$event} is sent but nobody listens: add it to ModuleListeners.");
        }
    }

    #[Test]
    public function the_listed_listeners_are_the_only_ones_and_run_in_order(): void
    {
        // Discovery is off (bootstrap/app.php): what is listed is what runs.
        foreach (ModuleListeners::LISTENERS as $event => $listeners) {
            $this->assertCount(count($listeners), Event::getListeners($event), "{$event}: a listener is registered that ModuleListeners does not list.");
        }

        $this->assertSame([
            [DeliveriesFollowOrder::class, 'close'],
            [PaymentsFollowOrder::class, 'orderCancelled'],
            [WalletFollowsOrder::class, 'orderCancelled'],
            [PromoLimits::class, 'orderCancelled'],
            // Its TastyLife Plus free delivery and points voucher come back.
            [PlusBenefits::class, 'onOrderCancelled'],
        ], ModuleListeners::LISTENERS[OrderCancelled::class], 'The delivery is closed before the payment is settled, as when these were calls.');
    }

    #[Test]
    public function module_events_carry_plain_values_and_are_heard_at_once(): void
    {
        foreach (self::moduleEvents() as $event) {
            $constructor = (new ReflectionClass($event))->getConstructor();
            $this->assertNotNull($constructor, $event);

            foreach ($constructor->getParameters() as $parameter) {
                $type = $parameter->getType();
                $this->assertInstanceOf(ReflectionNamedType::class, $type, "{$event}::\${$parameter->getName()}");
                $name = $type->getName();
                $this->assertTrue(
                    $type->isBuiltin() || is_subclass_of($name, BackedEnum::class),
                    "{$event}::\${$parameter->getName()} is a {$name}: send ids and plain values, not models.",
                );
            }
        }

        // Heard inside the sender's transaction: none of their listeners is
        // queued, and none waits for the commit.
        foreach (ModuleListeners::LISTENERS as $event => $listeners) {
            if (! is_subclass_of($event, ModuleEvent::class)) {
                continue;
            }

            foreach ($listeners as $listener) {
                $class = is_array($listener) ? $listener[0] : $listener;
                $this->assertFalse(is_subclass_of($class, ShouldQueue::class), "{$class} must run at once, inside the sender's transaction.");
                if (is_array($listener)) {
                    $this->assertTrue(method_exists($listener[0], $listener[1]), "{$listener[0]}::{$listener[1]} does not exist.");
                }
            }
        }
    }

    #[Test]
    public function a_failing_listener_undoes_the_cancellation(): void
    {
        $this->seedRoles();
        $branch = Branch::factory()->create();
        Driver::factory()->readyInGombe()->create();
        $order = Order::factory()->ready()->create(['branch_id' => $branch->id]);
        $delivery = app(DispatchService::class)->dispatch($order);

        // After Fulfilment has closed the delivery, something fails.
        Event::listen(OrderCancelled::class, function (): void {
            throw new RuntimeException('listener failed');
        });

        try {
            app(OrderStateMachine::class)->transition($order, OrderStatus::Cancelled, null, 'Customer called');
            $this->fail('The failure should reach the caller.');
        } catch (RuntimeException $e) {
            $this->assertSame('listener failed', $e->getMessage());
        }

        // Nothing half-done: the order and its delivery are as they were.
        $this->assertSame(OrderStatus::Ready, $order->fresh()->status);
        $this->assertSame(DeliveryStage::OfferPending, $delivery->fresh()->stage);
        $this->assertSame(1, $delivery->offers()->where('status', 'offered')->count());
    }
}
