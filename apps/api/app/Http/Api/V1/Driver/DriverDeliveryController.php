<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Driver;

use App\Application\Audit\AuditLogger;
use App\Application\Deliveries\DeliveryProofs;
use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Deliveries\FailedDeliveries;
use App\Application\Dispatch\DeliveryGrouping;
use App\Application\Handover\HandoverService;
use App\Application\Support\SupportCases;
use App\Domain\Deliveries\DeliveryStage;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Resources\DriverDeliveryResource;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\DeliveryFailure;
use App\Models\Driver;
use App\Support\SystemText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class DriverDeliveryController extends Controller
{
    public function __construct(
        private readonly DeliveryStateMachine $stages,
        private readonly HandoverService $handover,
    ) {}

    /**
     * What the driver is doing right now.
     *
     * The authoritative answer, and the thing the app renders after any
     * reconnection. It returns offline or idle rather than 404 when there is
     * no delivery, so the app always has a server-supplied state to display
     * and never has to invent one.
     */
    public function current(Request $request): JsonResponse
    {
        $driver = $this->driver($request);
        $delivery = $driver->activeDelivery();

        if ($delivery === null) {
            return ApiResponse::data([
                'stage' => $driver->isOnline() ? DeliveryStage::Idle->value : DeliveryStage::Offline->value,
                'stage_label' => $driver->isOnline()
                    ? DeliveryStage::Idle->label()
                    : DeliveryStage::Offline->label(),
                'delivery' => null,
                'ended' => $this->recentlyEnded($driver),
            ]);
        }

        $others = $driver->liveDeliveries()->with('order.branch.restaurant')->get()
            ->reject(fn (Delivery $other): bool => (int) $other->getKey() === (int) $delivery->getKey())
            ->values();

        return ApiResponse::data([
            'stage' => $delivery->stageValue()->value,
            'stage_label' => $delivery->stageValue()->label(),
            'delivery' => DriverDeliveryResource::make($this->loaded($delivery)),

            /*
             * Grouped deliveries (tracker G-124). The delivery above is the
             * one to act on now: anything still to collect first. The others
             * the driver carries are listed here; each keeps its own code
             * and becomes "delivery" when its turn comes.
             */
            'also_carrying' => $others->map(fn (Delivery $other): array => [
                'id' => (string) $other->getAttribute('public_id'),
                'stage' => $other->stageValue()->value,
                'stage_label' => $other->stageValue()->label(),
                'order_reference' => $other->orderReference(),
                'restaurant' => $other->pickupBranch()?->getRelationValue('restaurant')?->getAttribute('name'),
                'dropoff_area' => $other->dropoffArea(),
            ])->all(),
            // Whether a second order may still be offered: the app then keeps
            // looking for offers during this delivery.
            'grouped_offers_possible' => $others->isEmpty()
                && in_array($delivery->stageValue()->value, Delivery::BEFORE_PICKUP, true)
                && $delivery->getAttribute('group_id') === null
                && ($branch = $delivery->pickupBranch()) !== null
                && app(DeliveryGrouping::class)->enabledFor($branch),
        ]);
    }

    /**
     * A delivery that operations or the customer took away in the last
     * fifteen minutes (audit DA-08).
     *
     * The app used to drop back to the home screen with no word of why; a
     * driver holding the food had no instruction at all.
     *
     * @return array<string, mixed>|null
     */
    private function recentlyEnded(Driver $driver): ?array
    {
        $ended = Delivery::query()
            ->where('driver_id', $driver->id)
            ->whereIn('stage', [DeliveryStage::Cancelled->value, DeliveryStage::Reassigned->value])
            ->where('cancelled_at', '>', now()->subMinutes(15))
            ->latest('cancelled_at')
            ->with('order')
            ->first();

        if ($ended === null) {
            return null;
        }

        return [
            'id' => $ended->public_id,
            'outcome' => $ended->getAttribute('stage') instanceof DeliveryStage
                ? $ended->getAttribute('stage')->value
                : (string) $ended->getAttribute('stage'),
            'reason' => SystemText::render($ended->getAttribute('cancellation_reason')),
            'order_reference' => $ended->order?->getAttribute('reference'),
            // Collected and not handed over: the app tells the driver what to
            // do with the food.
            'had_food' => $ended->getAttribute('picked_up_at') !== null,
            // Reported by this driver as failed (G-131): what to do with it.
            'food_instruction' => DeliveryFailure::query()->where('delivery_id', $ended->id)->value('food_instruction'),
            'ended_at' => $ended->getAttribute('cancelled_at')?->toIso8601String(),
        ];
    }

    public function advance(Request $request, string $delivery): JsonResponse
    {
        $validated = $request->validate([
            'to_stage' => ['required', 'string', Rule::in(array_map(
                fn (DeliveryStage $s): string => $s->value,
                // Only stages a driver can reach by their own action. Cancelled
                // and reassigned are administrative, and delivered is reachable
                // only through a verified handover code.
                [
                    DeliveryStage::ToRestaurant, DeliveryStage::AtRestaurant,
                    DeliveryStage::PickedUp, DeliveryStage::ToCustomer,
                    DeliveryStage::Arrived, DeliveryStage::Handover,
                ],
            ))],
        ]);

        $updated = $this->stages->advance(
            $this->findOwn($request, $delivery),
            DeliveryStage::from($validated['to_stage']),
            $this->driver($request),
        );

        return ApiResponse::data(DriverDeliveryResource::make($this->loaded($updated)));
    }

    /**
     * Submit the code the customer read out.
     */
    public function handover(Request $request, string $delivery): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:16'],
            // The cash the driver confirmed taking at the door, in minor
            // units (report D3). Optional: older apps do not send it.
            'cash_collected_centimes' => ['sometimes', 'nullable', 'integer', 'min:0'],
        ]);

        $completed = $this->handover->verify(
            $this->findOwn($request, $delivery),
            $this->driver($request),
            $validated['code'],
            isset($validated['cash_collected_centimes']) ? (int) $validated['cash_collected_centimes'] : null,
        );

        return ApiResponse::data([
            'delivery' => DriverDeliveryResource::make($this->loaded($completed)),
            'earning' => self::earningOf($completed),
        ]);
    }

    /**
     * Photograph the hand-over (feature #41). Multipart, one photo. Kept
     * private, without its location data; a new photo replaces the last.
     */
    public function proofPhoto(Request $request, string $delivery): JsonResponse
    {
        $validated = $request->validate([
            'photo' => ['required', 'file', 'mimetypes:image/jpeg,image/png,image/webp', 'max:'.max(256, (int) config('handover.proof_photo.max_kilobytes', 8192))],
        ]);

        $updated = app(DeliveryProofs::class)->store(
            $this->findOwn($request, $delivery),
            $this->driver($request),
            $validated['photo'],
        );

        return ApiResponse::data(DriverDeliveryResource::make($this->loaded($updated)), status: 201);
    }

    /**
     * Leave the order at the door, as the customer asked (feature #41).
     * Needs the photo above first; completes the delivery without a code.
     */
    public function leftAtDoor(Request $request, string $delivery): JsonResponse
    {
        $completed = $this->handover->leaveAtDoor(
            $this->findOwn($request, $delivery),
            $this->driver($request),
        );

        return ApiResponse::data([
            'delivery' => DriverDeliveryResource::make($this->loaded($completed)),
            'earning' => self::earningOf($completed),
        ]);
    }

    /**
     * What the finished delivery paid: the trip and the customer's tip
     * (tracker #54), in their own currencies.
     *
     * @return array<string, mixed>|null
     */
    private static function earningOf(Delivery $delivery): ?array
    {
        $earning = $delivery->earning()->first();

        if ($earning === null) {
            return null;
        }

        $tip = $delivery->tipEarning()->first();

        return [
            'amount_centimes' => $earning->amount_centimes,
            'currency' => (string) ($earning->getAttribute('currency') ?? 'CDF'),
            'tip_centimes' => (int) ($tip?->getAttribute('amount_centimes') ?? 0),
            'tip_currency' => $tip?->getAttribute('currency'),
            'earned_at' => $earning->earned_at->toIso8601String(),
        ];
    }

    /**
     * Ask operations for help with this delivery (audit NF-102): the code is
     * locked, expired, or the customer cannot show it. The driver used to be
     * left holding the food with no way to reach anyone.
     */
    public function help(Request $request, string $delivery): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $model = $this->findOwn($request, $delivery);

        /** @var DeliveryStage $stage */
        $stage = $model->getAttribute('stage');
        if ($stage->isTerminal()) {
            throw DomainException::of(ErrorCode::InvalidStageTransition);
        }

        $model->forceFill([
            'help_requested_at' => now(),
            'help_reason' => $validated['reason'] ?? null,
        ])->save();

        app(AuditLogger::class)->record(
            'delivery.help_requested',
            subject: $model,
            actor: $request->user(),
            reason: $validated['reason'] ?? null,
        );

        // An urgent support case for the operations team, with its
        // response target (audit G-129). Sent again, it is the same case.
        $case = app(SupportCases::class)->openForDriverHelp($model, $request->user(), (string) ($validated['reason'] ?? ''));

        return ApiResponse::data([
            'case_reference' => $case->getAttribute('reference'),
            'help_requested_at' => now()->toIso8601String(),
            'message' => __('Operations have been told and will contact you.'),
        ]);
    }

    /**
     * The handover failed: customer not reachable, wrong address, refused,
     * or unsafe (audit G-131). Multipart, with a photo where it helps. The
     * driver is released and told what to do with the food.
     */
    public function failed(Request $request, string $delivery): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', Rule::in(DeliveryFailure::REASONS)],
            'note' => ['nullable', 'string', 'max:500'],
            // 8 MB: a phone photo of a door or a street.
            'photo' => ['nullable', 'file', 'mimetypes:image/jpeg,image/png', 'max:8192'],
            'lat' => ['nullable', 'numeric', 'between:-90,90'],
            'lng' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $failure = app(FailedDeliveries::class)->report(
            $this->findOwn($request, $delivery),
            $this->driver($request),
            $validated['reason'],
            $validated['note'] ?? null,
            $request->file('photo'),
            isset($validated['lat']) ? (float) $validated['lat'] : null,
            isset($validated['lng']) ? (float) $validated['lng'] : null,
        );

        return ApiResponse::data([
            'id' => $failure->public_id,
            'reason' => $failure->reason,
            'food_instruction' => $failure->food_instruction,
            'message' => $failure->food_instruction === 'discard'
                ? __('Thank you. You do not need to return the food. You are free for the next order.')
                : __('Thank you. Take the food back to the restaurant. You are free for the next order.'),
        ], status: 201);
    }

    private function findOwn(Request $request, string $publicId): Delivery
    {
        $delivery = Delivery::where('public_id', $publicId)
            ->where('driver_id', $this->driver($request)->id)
            ->first();

        if ($delivery === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        return $delivery;
    }

    private function loaded(Delivery $delivery): Delivery
    {
        return $delivery->load([
            'order.items', 'order.branch.restaurant', 'order.address', 'order.customer', 'handoverCode',
        ]);
    }

    private function driver(Request $request): Driver
    {
        return $request->attributes->get('driver');
    }
}
