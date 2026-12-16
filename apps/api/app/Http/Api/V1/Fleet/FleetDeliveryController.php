<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Fleet;

use App\Application\Audit\AuditLogger;
use App\Application\Deliveries\DeliveryStateMachine;
use App\Application\Dispatch\DispatchService;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * A fleet hands an order its driver cannot do back to TastyLife's dispatch
 * (docs/fleet/README.md): before the food is collected only (NF-035), with a
 * reason, and straight back into dispatch so it never waits for nobody.
 */
final class FleetDeliveryController extends Controller
{
    public function __construct(
        private readonly DeliveryStateMachine $stages,
        private readonly DispatchService $dispatch,
    ) {}

    public function release(Request $request, string $delivery): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:500']]);

        $model = Delivery::query()->where('public_id', $delivery)
            ->whereHas('driver', fn ($q) => $q->where('fleet_partner_id', (int) $request->attributes->get('fleet_id')))
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $replacement = $this->stages->reassign($model, $request->user(), 'Fleet: '.trim($validated['reason']));
        $this->dispatch->redispatch($replacement->fresh());

        app(AuditLogger::class)->record('fleet.delivery.released', $model, $request->user(), trim($validated['reason']));

        return ApiResponse::data(['delivery_id' => $replacement->public_id, 'released' => true]);
    }
}
