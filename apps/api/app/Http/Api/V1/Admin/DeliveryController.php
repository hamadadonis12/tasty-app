<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Deliveries\AdminDeliverySearch;
use App\Application\Deliveries\DeliveryProofs;
use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchService;
use App\Application\Dispatch\DriverEligibility;
use App\Application\Handover\HandoverService;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Resources\DeliveryProofPresenter;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\DispatchAttempt;
use App\Models\DispatchOffer;
use App\Models\Driver;
use App\Support\SystemText;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class DeliveryController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function __construct(
        private readonly DeliveryStateMachine $stages,
        private readonly DispatchService $dispatch,
        private readonly HandoverService $handover,
        private readonly AuditLogger $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDeliveryView);

        $validated = $request->validate(AdminDeliverySearch::rules() + [
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        // Shared with the deliveries download (G-129).
        // Only the administrator's cities (tracker B1).
        $deliveries = $this->inAdminCities(app(AdminDeliverySearch::class)->query($validated), 'order.branch.city_id')
            ->with(['order.branch.restaurant', 'driver.user', 'driver.activeVehicle'])
            ->orderByDesc('id')
            ->paginate(min((int) ($validated['per_page'] ?? 25), 100));

        $deliveries->setCollection($deliveries->getCollection()->map(fn (Delivery $d): array => $this->summary($d)));

        return ApiResponse::paginated($deliveries);
    }

    public function show(Request $request, string $delivery): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDeliveryView);

        $model = $this->find($delivery);

        return ApiResponse::data($this->summary($model) + [
            'events' => $model->events->map(fn ($e): array => [
                'from' => $e->from_stage,
                'to' => $e->to_stage,
                'actor_type' => $e->actor_type,
                // Codes worded for the reader; typed text as written (NF-063).
                'reason' => SystemText::render($e->reason),
                'occurred_at' => $e->occurred_at->toIso8601String(),
            ])->values()->all(),

            'offers' => $model->offers->map(fn (DispatchOffer $o): array => [
                'id' => $o->public_id,
                'driver' => $o->driver->user->name,
                'rank' => $o->rank,
                'score' => $o->score,
                'status' => $o->status,
                'offered_at' => $o->offered_at->toIso8601String(),
                'expires_at' => $o->expires_at->toIso8601String(),
                'responded_at' => $o->responded_at?->toIso8601String(),
            ])->values()->all(),

            'dispatch_attempts' => $model->attempts->map(fn (DispatchAttempt $a): array => [
                'ring_reached' => $a->ring_reached,
                'candidates_found' => $a->candidates_found,
                'outcome' => $a->outcome,
                'occurred_at' => $a->occurred_at->toIso8601String(),
                // The reason each driver was excluded, so "why did nobody take
                // this" has an answer rather than a shrug.
                'rejections' => $a->rejections->map(fn ($r): array => [
                    'driver' => $r->driver->user->name,
                    'reason' => $r->reason,
                ])->values()->all(),
            ])->values()->all(),

            'handover' => [
                // Whether it locked and how many tries are left. Never the
                // code, and never its hash - an administrator has no more
                // business holding the customer's code than a driver does.
                'attempts' => $model->handoverAttempts->map(fn ($a): array => [
                    'result' => $a->result,
                    'attempted_at' => $a->attempted_at->toIso8601String(),
                ])->values()->all(),
                'locked' => (bool) $model->handoverCode?->isLocked(),
                'attempts_remaining' => $model->handoverCode?->attemptsRemaining(),
            ],

            // The driver's photo of the hand-over (feature #41): whether
            // there is one. The photo itself comes from proofPhoto() below.
            'proof' => DeliveryProofPresenter::make($model, signedLink: false),
        ]);
    }

    /**
     * The hand-over photo itself (feature #41), for the console's own
     * authenticated route, like failed-delivery evidence. Every view is on
     * the record.
     */
    public function proofPhoto(Request $request, string $delivery): Response
    {
        $this->requirePermission($request, Permission::AdminDeliveryView);

        $model = $this->find($delivery);

        if ($model->getAttribute('proof_photo_path') === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        app(AuditLogger::class)->record('delivery.proof_photo_viewed', $model, $request->user());

        return new Response(app(DeliveryProofs::class)->bytes($model), 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'inline; filename="delivery.jpg"',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function cancel(Request $request, string $delivery): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDeliveryIntervene);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $cancelled = $this->stages->cancel($this->find($delivery), $request->user(), $validated['reason']);

        return ApiResponse::data($this->summary($cancelled->fresh()->load(['order.branch.restaurant', 'driver.user'])));
    }

    /**
     * Lift a handover-code lock after too many wrong codes.
     *
     * A person decides, with a reason, and it is audited: the lock exists to
     * stop guessing, so nobody else can lift it (audit G-149).
     */
    public function unlockHandover(Request $request, string $delivery): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDeliveryIntervene);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $model = $this->find($delivery);
        $this->handover->unlock($model);
        $model->forceFill(['help_requested_at' => null, 'help_reason' => null])->save();
        $this->audit->record('delivery.handover_unlocked', $model, $request->user(), $validated['reason']);

        return ApiResponse::data($this->summary($model->fresh()->load(['order.branch.restaurant', 'driver.user'])));
    }

    /**
     * Mark the delivery delivered (staging report R5): the customer has the
     * food but the handover code could not be confirmed in the app. Only
     * once the driver has collected the food; the reason is required and
     * goes to the audit trail and the delivery's history.
     */
    public function markDelivered(Request $request, string $delivery): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDeliveryIntervene);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $completed = $this->handover->completeByOperations($this->find($delivery), $request->user(), $validated['reason']);

        return ApiResponse::data($this->summary($completed->fresh()->load(['order.branch.restaurant', 'driver.user'])));
    }

    /**
     * Take the delivery off its driver and return it to dispatch.
     */
    public function reassign(Request $request, string $delivery): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDeliveryIntervene);

        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $replacement = $this->stages->reassign($this->find($delivery), $request->user(), $validated['reason']);

        // Straight back into dispatch, so an operator does not have to
        // remember a second step while an order sits cooling.
        $this->dispatch->redispatch($replacement->fresh());

        return ApiResponse::data(
            $this->summary($replacement->fresh()->load(['order.branch.restaurant', 'driver.user']))
        );
    }

    /**
     * Give the order to a driver operations chose (close-out: live
     * operations map).
     *
     * A delivery a driver holds (before the food is collected) is taken off
     * them first, exactly as "reassign" does; then the chosen driver gets an
     * offer of their own to accept. If they cannot be offered it after all,
     * the order goes back to normal dispatch so it is never left waiting for
     * nobody. Refused straight away, changing nothing, when the chosen driver
     * is not eligible.
     */
    public function offerToDriver(Request $request, string $delivery): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDeliveryIntervene);

        $validated = $request->validate([
            'driver_id' => ['required', 'uuid'],
            'reason' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $model = $this->find($delivery);
        $driver = $this->inAdminCities(Driver::query(), 'city_id')->where('public_id', $validated['driver_id'])->with('activeVehicle')
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        if ((int) $model->driver_id === (int) $driver->id && ! $model->stage->isTerminal()) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['driver_id' => [__('This driver already has the order.')]]);
        }

        $precheck = app(DriverEligibility::class)->rejectFor($driver, $model);
        if ($precheck !== null) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'driver_id' => [__('That driver cannot take this order now.')],
                'reason_code' => $precheck,
            ]);
        }

        $target = $model;
        if ($model->driver_id !== null) {
            $target = $this->stages->reassign($model, $request->user(), trim($validated['reason']))->fresh() ?? $model;
        }

        $result = $this->dispatch->offerToChosenDriver($target, $driver);

        $this->audit->record('delivery.offered_to_driver', $target, $request->user(), trim($validated['reason']), [
            'driver_id' => $model->driver?->public_id,
        ], [
            'driver_id' => $driver->public_id,
            'offered' => $result['offer'] !== null,
            'refused' => $result['refused'],
        ]);

        if ($result['offer'] === null) {
            $this->dispatch->redispatch($target);

            throw DomainException::of(ErrorCode::ValidationFailed, [
                'driver_id' => [__('That driver could not be offered the order. It went back to normal dispatch.')],
                'reason_code' => $result['refused'],
            ]);
        }

        return ApiResponse::data([
            'delivery_id' => $target->public_id,
            'offer_expires_at' => $result['offer']->getAttribute('expires_at')?->toIso8601String(),
        ]);
    }

    public function offers(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDispatchView);

        $request->validate(['per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);

        $offers = $this->inAdminCities(DispatchOffer::query(), 'delivery.order.branch.city_id')
            ->with(['driver.user', 'delivery.order', 'groupedWith.order'])
            ->orderByDesc('id')
            ->paginate(min((int) $request->integer('per_page', 25), 100));

        $offers->setCollection($offers->getCollection()->map(fn (DispatchOffer $o): array => [
            'id' => $o->public_id,
            'driver' => $o->driver->user->name,
            'order_reference' => $o->delivery->order->reference,
            'status' => $o->status,
            'rank' => $o->rank,
            'score' => $o->score,
            'offered_at' => $o->offered_at->toIso8601String(),
            'expires_at' => $o->expires_at->toIso8601String(),
            'responded_at' => $o->responded_at?->toIso8601String(),
            // Offered as a second order to a driver already on their way (G-124).
            'grouped_with_reference' => self::groupedWithReference($o),
            'group_extra_minutes' => $o->getAttribute('group_extra_minutes'),
        ]));

        return ApiResponse::paginated($offers);
    }

    /** The order a second-order offer joins (G-124). */
    private static function groupedWithReference(DispatchOffer $offer): ?string
    {
        $host = $offer->getAttribute('grouped_with_delivery_id') === null ? null : $offer->getRelationValue('groupedWith');

        return $host instanceof Delivery ? $host->orderReference() : null;
    }

    private function find(string $publicId): Delivery
    {
        return $this->inAdminCities(Delivery::where('public_id', $publicId), 'order.branch.city_id')
            ->with([
                'order.branch.restaurant', 'driver.user', 'driver.activeVehicle',
                'events', 'offers.driver.user', 'attempts.rejections.driver.user',
                'handoverAttempts', 'handoverCode',
            ])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    private function summary(Delivery $delivery): array
    {
        return [
            'id' => $delivery->public_id,
            'stage' => $delivery->stage->value,
            'stage_label' => $delivery->stage->label(),
            'order_reference' => $delivery->order->reference,
            'restaurant' => $delivery->order->branch->restaurant->name,
            'branch' => $delivery->order->branch->name,
            'driver' => $delivery->driver === null ? null : [
                'name' => $delivery->driver->user->name,
                'vehicle' => $delivery->driver->activeVehicle?->type->value,
            ],
            'branch_h3' => $delivery->branch_h3,
            'customer_h3' => $delivery->customer_h3,
            'pickup_eta_at' => $delivery->pickup_eta_at?->toIso8601String(),
            'dropoff_eta_at' => $delivery->dropoff_eta_at?->toIso8601String(),
            'payout_centimes' => $delivery->payout_centimes,
            'payout_currency' => (string) ($delivery->getAttribute('payout_currency') ?? 'CDF'),
            'assigned_at' => $delivery->assigned_at?->toIso8601String(),
            'delivered_at' => $delivery->delivered_at?->toIso8601String(),
            'cancellation_reason' => SystemText::render($delivery->cancellation_reason),
            'help_requested_at' => $delivery->getAttribute('help_requested_at')?->toIso8601String(),
            'help_reason' => $delivery->getAttribute('help_reason'),
            // Handed to operations by the system: nobody took it, or it
            // stopped moving (report R1, P3, bug 6).
            'escalated_at' => $delivery->getAttribute('escalated_at')?->toIso8601String(),
            'escalation_reason' => $delivery->getAttribute('escalation_reason'),
            // "Mark delivered" is offered once the food is collected (R5).
            'can_mark_delivered' => $delivery->stage->hasCustomerOrder(),
            'completed_by_operations' => (bool) $delivery->getAttribute('completed_by_operations'),
            'updated_at' => $delivery->updated_at->toIso8601String(),
            // Carried together with other orders by the same driver (G-124).
            'group' => $this->group($delivery),
        ];
    }

    /**
     * The other deliveries in this one's group, if it has one (G-124).
     *
     * @return array{id: string, deliveries: list<array{id: string, order_reference: ?string, stage: string}>}|null
     */
    private function group(Delivery $delivery): ?array
    {
        $group = $delivery->getAttribute('group_id');

        if ($group === null) {
            return null;
        }

        return [
            'id' => (string) $group,
            'deliveries' => Delivery::query()->where('group_id', $group)->whereKeyNot($delivery->getKey())
                ->with('order:id,reference')->orderBy('id')->get()
                ->map(fn (Delivery $other): array => [
                    'id' => (string) $other->getAttribute('public_id'),
                    'order_reference' => $other->orderReference(),
                    'stage' => $other->stageValue()->value,
                ])->values()->all(),
        ];
    }
}
