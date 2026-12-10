<?php

declare(strict_types=1);

namespace App\Application\Deliveries;

use App\Application\Audit\AuditLogger;
use App\Application\Earnings\EarningsLedger;
use App\Application\Orders\OrderStateMachine;
use App\Application\Realtime\EventBus;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Orders\CancellationReason;
use App\Domain\Orders\OrderStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\Delivery;
use App\Models\DeliveryEvent;
use App\Models\DeliveryFailure;
use App\Models\Driver;
use App\Models\Order;
use App\Models\User;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Deliveries that cannot be handed over (audit G-131).
 *
 * The driver is at the door and nobody answers, or the pin is in the wrong
 * place. Before this there was no way out but asking operations for help and
 * waiting. Now:
 *
 * 1. The driver reports it, with a reason, a photo where one makes sense and
 *    their position. "Customer not reachable" is accepted only after the
 *    configured wait at the door, so nobody is given up on too early.
 * 2. The driver is released at once and told what to do with the food (the
 *    rule in config/orders.php), and paid for the trip: the failure was not
 *    theirs.
 * 3. The customer is told in the app straight away.
 * 4. Operations decide: the food came back to the restaurant or was thrown
 *    away. Either way the order is cancelled with its own reason, which the
 *    customer reads; an order paid online is flagged for a refund by the
 *    usual cancellation path.
 */
final class FailedDeliveries
{
    /** Stages from which a driver can report that the handover failed. */
    private const REPORTABLE = [DeliveryStage::PickedUp, DeliveryStage::ToCustomer, DeliveryStage::Arrived, DeliveryStage::Handover];

    /** Reasons that need a photo of where the driver was. */
    private const PHOTO_REQUIRED = ['customer_unreachable', 'wrong_address'];

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly EventBus $events,
        private readonly OrderStateMachine $orders,
        private readonly EarningsLedger $earnings,
    ) {}

    public function report(
        Delivery $delivery,
        Driver $driver,
        string $reason,
        ?string $note,
        ?UploadedFile $photo,
        ?float $lat,
        ?float $lng,
    ): DeliveryFailure {
        if (in_array($reason, self::PHOTO_REQUIRED, true) && $photo === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'photo' => [__('Take a photo of where you are, so support can see it.')],
            ]);
        }

        $path = $photo === null ? null : $this->storeEvidence($delivery, $photo);

        try {
            $failure = DB::transaction(function () use ($delivery, $driver, $reason, $note, $path, $lat, $lng): DeliveryFailure {
                $delivery = Delivery::query()->whereKey($delivery->id)->lockForUpdate()->firstOrFail();

                if ($delivery->driver_id !== $driver->id) {
                    throw DomainException::of(ErrorCode::NotFound);
                }

                // Already reported: the same answer again, not a second report.
                $existing = DeliveryFailure::query()->where('delivery_id', $delivery->id)->first();
                if ($existing !== null) {
                    return $existing;
                }

                $from = $delivery->getAttribute('stage');

                if (! $from instanceof DeliveryStage) {
                    throw DomainException::of(ErrorCode::InvalidStageTransition);
                }

                if (! in_array($from, self::REPORTABLE, true)) {
                    throw DomainException::of(ErrorCode::InvalidStageTransition, [
                        'from' => $from->value,
                        'hint' => __('A failed delivery can be reported once you have collected the order.'),
                    ]);
                }

                if ($reason === 'customer_unreachable') {
                    $this->requireWaited($delivery, $from);
                }

                $order = Order::query()->whereKey($delivery->order_id)->lockForUpdate()->firstOrFail();
                $instruction = config('orders.failed_delivery_food_rule') === 'discard' ? 'discard' : 'return';

                $failure = DeliveryFailure::create([
                    'delivery_id' => $delivery->id,
                    'order_id' => $order->id,
                    'driver_id' => $driver->id,
                    'reason' => $reason,
                    'note' => $note === null ? null : mb_substr(trim($note), 0, 500),
                    'evidence_path' => $path,
                    'lat' => $lat,
                    'lng' => $lng,
                    'food_instruction' => $instruction,
                    'reported_at' => now(),
                    'status' => 'open',
                ]);

                // A code, worded in the reader's language when it is shown
                // (audit NF-054; Support/SystemText.php).
                $code = self::reasonCode($reason);

                $delivery->forceFill([
                    'stage' => DeliveryStage::Cancelled,
                    'cancelled_at' => now(),
                    'cancellation_reason' => $code,
                ])->save();

                DeliveryEvent::create([
                    'delivery_id' => $delivery->id,
                    'from_stage' => $from->value,
                    'to_stage' => DeliveryStage::Cancelled->value,
                    'actor_type' => 'driver',
                    'actor_id' => $driver->id,
                    // The driver's login, like every other history row
                    // (audit NF-056).
                    'actor_user_id' => $driver->user_id,
                    'reason' => $code,
                    'occurred_at' => now(),
                ]);

                // The driver made the trip; the failure was not theirs.
                $this->earnings->recordFor($delivery);

                // Free for the next order at once.
                $driver->forceFill(['idle_since' => now()])->save();

                $order->forceFill(['delivery_failed_at' => now()])->save();

                $this->audit->record('delivery.failed', $delivery, User::query()->find($driver->user_id), $note, after: [
                    'reason' => $reason,
                    'food' => $instruction,
                    'has_photo' => $path !== null,
                ]);

                $this->events->deliveryStageChanged($delivery, $from->value, DeliveryStage::Cancelled->value);
                $this->events->orderUpdated($order, 'delivery_failed');
                $this->tellCustomer($order, $reason);

                return $failure;
            });
        } catch (\Throwable $e) {
            if ($path !== null) {
                Storage::disk('documents')->delete($path);
            }

            throw $e;
        }

        // A repeated report kept the first photo; this one is not needed.
        if ($path !== null && $failure->evidence_path !== $path) {
            Storage::disk('documents')->delete($path);
        }

        return $failure;
    }

    /**
     * Operations close a failed delivery: the food came "returned" to the
     * restaurant or was "discarded". The order is cancelled with its own
     * reason; money already paid is flagged for a refund by the cancellation.
     */
    public function resolve(DeliveryFailure $failure, string $outcome, User $actor, ?string $note): DeliveryFailure
    {
        return DB::transaction(function () use ($failure, $outcome, $actor, $note): DeliveryFailure {
            $failure = DeliveryFailure::query()->whereKey($failure->id)->lockForUpdate()->firstOrFail();

            if (! $failure->isOpen()) {
                throw DomainException::of(ErrorCode::InvalidStageTransition, [
                    'hint' => __('This failed delivery has already been resolved.'),
                ]);
            }

            $order = Order::query()->findOrFail($failure->order_id);
            $paid = $order->paymentState() === 'paid';

            $failure->forceFill([
                'status' => $outcome,
                'resolution_note' => $note,
                'refund_due' => $paid,
                'resolved_by' => $actor->id,
                'resolved_at' => now(),
            ])->save();

            if (! $order->status->isTerminal()) {
                $this->orders->transition(
                    $order,
                    OrderStatus::Cancelled,
                    $actor,
                    // A code: what happened to the food. Why the delivery
                    // failed stays on the failure itself.
                    $outcome === 'discarded' ? 'delivery_failed_food_discarded' : 'delivery_failed_food_returned',
                    CancellationReason::DeliveryFailed,
                );
            }

            $this->audit->record('delivery.failure_resolved', $failure, $actor, $note, after: [
                'outcome' => $outcome,
                'refund_due' => $paid,
            ]);

            return $failure->fresh() ?? $failure;
        });
    }

    /**
     * Photos of failed deliveries are deleted after the same period as
     * proof-of-delivery photos (G-45; config/retention.php), counted from
     * the report. One still open, or on an order with an open dispute, is
     * kept. The report itself stays; only the photo goes.
     *
     * @param  list<int>  $keepOrderIds  orders with an open dispute
     */
    public function pruneEvidence(array $keepOrderIds = []): int
    {
        $days = max(1, (int) config('retention.delivery_proof_photos_days', 90));
        $removed = 0;

        DeliveryFailure::query()
            ->whereNotNull('evidence_path')
            ->where('status', '!=', 'open')
            ->where('reported_at', '<', now()->subDays($days))
            ->when($keepOrderIds !== [], fn ($q) => $q->whereNotIn('order_id', $keepOrderIds))
            ->lazyById(500)
            ->each(function (DeliveryFailure $failure) use (&$removed): void {
                Storage::disk('documents')->delete((string) $failure->evidence_path);
                $failure->forceFill(['evidence_path' => null])->save();
                $removed++;
            });

        return $removed;
    }

    public function evidence(DeliveryFailure $failure, User $viewer): Response
    {
        if ($failure->evidence_path === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $this->audit->record('delivery.failure_evidence_viewed', $failure, $viewer);

        $stored = Storage::disk('documents')->get($failure->evidence_path);

        if ($stored === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $png = str_contains($failure->evidence_path, '.png');

        return new Response(Crypt::decryptString($stored), 200, [
            'Content-Type' => $png ? 'image/png' : 'image/jpeg',
            'Content-Disposition' => 'inline; filename="evidence.'.($png ? 'png' : 'jpg').'"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /**
     * The code stored as the delivery's cancellation reason, one per reason
     * a driver can give. Worded by SystemText when it is shown.
     */
    public static function reasonCode(string $reason): string
    {
        return in_array($reason, DeliveryFailure::REASONS, true) ? 'delivery_failed_'.$reason : 'delivery_failed_other';
    }

    /** What the customer reads about their failed delivery. */
    public static function customerMessage(string $reason): string
    {
        return match ($reason) {
            'customer_unreachable' => __('Your driver waited at your address but could not reach you.'),
            'wrong_address' => __('Your driver could not find your address.'),
            'customer_refused' => __('The order was refused at the door.'),
            'unsafe_location' => __('Your driver could not safely reach your address.'),
            default => __('Your driver could not hand over your order.'),
        };
    }

    private function requireWaited(Delivery $delivery, DeliveryStage $from): void
    {
        if (! in_array($from, [DeliveryStage::Arrived, DeliveryStage::Handover], true)) {
            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'from' => $from->value,
                'hint' => __('Tell TastyLife you have arrived before reporting that the customer cannot be reached.'),
            ]);
        }

        $arrivedAt = DeliveryEvent::query()
            ->where('delivery_id', $delivery->id)
            ->where('to_stage', DeliveryStage::Arrived->value)
            ->max('occurred_at');

        $wait = (int) config('orders.failed_delivery_wait_minutes', 10);

        if ($arrivedAt !== null && now()->lt(Carbon::parse($arrivedAt)->addMinutes($wait))) {
            $left = (int) ceil(now()->diffInSeconds(Carbon::parse($arrivedAt)->addMinutes($wait)) / 60);

            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'hint' => __('Please wait :minutes more minutes and keep trying to reach the customer.', ['minutes' => max(1, $left)]),
                'wait_until' => Carbon::parse($arrivedAt)->addMinutes($wait)->toIso8601String(),
            ]);
        }
    }

    private function storeEvidence(Delivery $delivery, UploadedFile $photo): string
    {
        $extension = match ($photo->getMimeType()) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            default => throw DomainException::of(ErrorCode::ValidationFailed, [
                'photo' => [__('Upload a photo (JPEG or PNG).')],
            ]),
        };

        $path = "deliveries/{$delivery->public_id}/".Str::uuid().".{$extension}.enc";
        Storage::disk('documents')->put($path, Crypt::encryptString((string) file_get_contents((string) $photo->getRealPath())));

        return $path;
    }

    private function tellCustomer(Order $order, string $reason): void
    {
        $userId = $order->customer?->getAttribute('user_id');

        if ($userId === null) {
            return;
        }

        $this->events->notify((int) $userId, 'customer', [
            EventBus::translatable('We could not deliver your order'),
            EventBus::translatable('Order :reference could not be handed over. TastyLife support will contact you about what happens next.'),
        ], [
            'reference' => (string) $order->reference,
        ], ['type' => 'order.delivery_failed', 'order_id' => (string) $order->public_id, 'reason' => $reason]);
    }
}
