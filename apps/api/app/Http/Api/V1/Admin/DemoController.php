<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Dispatch\DispatchService;
use App\Application\Handover\HandoverService;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Demo affordance for a human running the walkthrough.
 *
 * The tester needs the customer's handover code, and the Driver API must never
 * give it to them - that would recreate the exact weakness the hashing
 * removes. So it is re-issued here instead, through an administrator's own
 * session, and the act is audited.
 *
 * Re-issued rather than revealed: the stored value is an Argon2id hash and
 * there is no way back from it. Calling this invalidates the previous code.
 *
 * Four separate things keep this away from production:
 *
 *   1. the route is registered only in local and testing, so in production it
 *      does not exist at all rather than existing and refusing
 *   2. DEMO_ENDPOINTS_ENABLED must also be on
 *   3. it requires an administrator permission
 *   4. it answers only for explicitly seeded demo orders
 *
 * The first is the one that matters. A 403 still tells a prober the endpoint
 * is there; a route that was never registered cannot be found at all.
 */
final class DemoController extends Controller
{
    public function __construct(
        private readonly HandoverService $handover,
        private readonly DispatchService $dispatch,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Run dispatch for an order, from a demo harness that cannot reach a
     * terminal.
     *
     * `php artisan demo:dispatch` does the same thing and is what a human
     * uses. This exists because the acceptance pass drives the journey from
     * inside the app on a simulator, which cannot start a process - so
     * without it the one step between "ready" and "a driver has an offer"
     * could not be exercised against the real H3 dispatch at all.
     *
     * It runs the same DispatchService the rest of the system runs. There is
     * no shortcut here: a driver who is not eligible still receives nothing.
     * The four guards on handoverCode() apply unchanged.
     */
    public function dispatchOrder(Request $request, string $order): JsonResponse
    {
        $this->guard($request);

        $model = Order::where('public_id', $order)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $delivery = $this->dispatch->dispatch($model);

        $this->audit->record('demo.dispatch', subject: $delivery, actor: $request->user());

        return ApiResponse::data([
            'delivery_id' => $delivery->public_id,
            'stage' => $delivery->stage->value,
            'offers' => $delivery->offers()->count(),
        ], status: 201);
    }

    public function handoverCode(Request $request, string $delivery): JsonResponse
    {
        $this->guard($request);

        $model = Delivery::where('public_id', $delivery)
            ->with('order')
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        /*
         * Seeded demo orders only.
         *
         * Without this the endpoint would re-issue the code for any delivery
         * that happened to exist in a local database - including one restored
         * from a production dump, which is a real thing people do when
         * reproducing a bug.
         */
        $prefix = (string) config('demo.order_reference_prefix');

        if (! str_starts_with($model->order->reference, $prefix)) {
            throw DomainException::of(ErrorCode::NotFound, [
                'hint' => "This endpoint answers only for seeded demo orders ({$prefix}…).",
            ]);
        }

        $code = $this->handover->issue($model);

        $this->audit->record(
            action: 'demo.handover_code.reissued',
            subject: $model,
            actor: $request->user(),
            reason: 'Demo walkthrough: code re-issued for the tester',
        );

        return ApiResponse::data([
            'delivery_id' => $model->public_id,
            'order_reference' => $model->order->reference,
            'code' => $code,
            'note' => 'This re-issues the code and invalidates any previous one. The stored '
                .'value is an Argon2id hash and cannot be read back. This route exists only '
                .'in local and testing environments.',
        ]);
    }

    private function guard(Request $request): void
    {
        /*
         * Defence in depth. The route is not registered outside local and
         * testing, so this should be unreachable there - but a future refactor
         * that moves the route must not silently re-expose it.
         */
        if (! app()->environment(['local', 'testing']) || ! config('demo.endpoints_enabled')) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        if (! $request->user()->hasPermissionTo(Permission::AdminDeliveryView->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }
    }
}
