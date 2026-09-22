<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Handover\HandoverService;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Demo affordances for a human running the walkthrough.
 *
 * The tester needs the customer's handover code, and the Driver API must never
 * give it to them - that would recreate the exact weakness the hashing
 * removes. So it is re-issued here instead, through an administrator's
 * session, and the act is audited.
 *
 * Re-issued rather than revealed: the stored value is an Argon2id hash and
 * there is no way back from it. That is the point, and it means this endpoint
 * invalidates the previous code as a side effect.
 *
 * Every route is behind DEMO_ENDPOINTS_ENABLED and returns 404 when off, so a
 * production deployment does not merely fail to advertise it - it does not
 * have it.
 */
final class DemoController extends Controller
{
    public function __construct(
        private readonly HandoverService $handover,
        private readonly AuditLogger $audit,
    ) {}

    public function handoverCode(Request $request, string $delivery): JsonResponse
    {
        $this->guard($request);

        $model = Delivery::where('public_id', $delivery)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $code = $this->handover->issue($model);

        $this->audit->record(
            action: 'demo.handover_code.reissued',
            subject: $model,
            actor: $request->user(),
            reason: 'Demo walkthrough: code re-issued for the tester',
        );

        return ApiResponse::data([
            'delivery_id' => $model->public_id,
            'code' => $code,
            'note' => 'This re-issues the code and invalidates any previous one. '
                .'The stored value is an Argon2id hash and cannot be read back; this endpoint '
                .'exists only because DEMO_ENDPOINTS_ENABLED is on.',
        ]);
    }

    private function guard(Request $request): void
    {
        // Absent rather than forbidden when disabled, so the endpoint cannot
        // be discovered on a deployment that does not intend to have it.
        if (! config('demo.endpoints_enabled')) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        if (! $request->user()->hasPermissionTo(Permission::AdminDeliveryView->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }
    }
}
