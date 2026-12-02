<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Audit\AuditLogger;
use App\Application\Handover\HandoverService;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\HandoverCode;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The code the customer reads out to the driver at the door.
 *
 * This is the one endpoint that returns a handover code in plaintext, and it
 * returns it only to the customer whose order it is. The driver's app never
 * receives it - it submits what the customer told them and the server decides.
 * That asymmetry is the whole point: the device doing the verifying must not
 * hold the answer, which was exactly the weakness of the hard-coded PIN this
 * replaced.
 *
 * Only the hash is stored. A request here mints a new code and invalidates the
 * previous one, so a code read aloud in the wrong doorway stops working the
 * moment the customer asks for another.
 */
final class HandoverCodeController extends Controller
{
    use ResolvesCustomer;

    public function __construct(
        private readonly HandoverService $handover,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Issue or rotate the code for the customer's own live delivery.
     */
    public function store(Request $request, string $order): JsonResponse
    {
        $customer = $this->customer($request);

        /*
         * Scoped by customer_id in the query.
         *
         * Another customer's order is indistinguishable from one that does not
         * exist - the same 404, with no hint that the reference was real. An
         * endpoint that hands out credentials must not also confirm which
         * order numbers exist.
         */
        $model = Order::where('public_id', $order)
            ->where('customer_id', $customer->id)
            ->first();

        if ($model === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $delivery = $model->delivery;

        /*
         * No delivery, or one that is not carrying the order yet.
         *
         * Before pickup there is nothing to hand over, and issuing a code then
         * would mean the customer holds a credential for an hour before anyone
         * needs it. The app shows a waiting state instead of a number.
         */
        if ($delivery === null || ! $delivery->stage->hasCustomerOrder() || $model->status->isTerminal()) {
            throw DomainException::of(ErrorCode::InvalidStageTransition, [
                'hint' => 'no_delivery_yet',
                'stage' => $delivery?->stage->value,
            ], __('Your code appears once a driver has collected your order.'));
        }

        $code = $this->handover->issue($delivery);

        /*
         * Audited without the digits.
         *
         * That somebody asked for a code, and when, is worth keeping. The code
         * itself is a credential: writing it to the audit trail would put it
         * in the one table built to be read later.
         */
        $this->audit->record(
            'customer.handover_code.issued',
            subject: $delivery,
            actor: $request->user(),
        );

        $record = HandoverCode::where('delivery_id', $delivery->id)->first();

        return ApiResponse::data([
            // Returned once, to this customer. It is not stored anywhere in
            // plaintext and no other endpoint will return it.
            'code' => $code,
            'expires_at' => $record?->expires_at?->toIso8601String(),
            'attempts_remaining' => $record?->attemptsRemaining(),
            'delivery_stage' => $delivery->stage->value,
        ], status: 201);
    }

    /**
     * Whether a code can be shown yet, without issuing one.
     *
     * So the tracking screen can render an honest waiting state rather than
     * asking for a credential it is not going to display.
     */
    public function show(Request $request, string $order): JsonResponse
    {
        $customer = $this->customer($request);

        $model = Order::where('public_id', $order)
            ->where('customer_id', $customer->id)
            ->first();

        if ($model === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $delivery = $model->delivery;
        $ready = $delivery !== null && $delivery->stage->hasCustomerOrder();

        return ApiResponse::data([
            'available' => $ready,
            'delivery_stage' => $delivery?->stage->value,
            // Deliberately absent: the code, its hash, and whether one has
            // been issued before.
            'reason' => $ready ? null : __('Your code appears once a driver has collected your order.'),
        ]);
    }
}
