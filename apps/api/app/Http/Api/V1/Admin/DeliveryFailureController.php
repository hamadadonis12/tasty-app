<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Deliveries\FailedDeliveries;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\DeliveryFailure;
use App\Support\Security\ContactMask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Failed deliveries, for operations to resolve (audit G-131).
 */
final class DeliveryFailureController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function __construct(private readonly FailedDeliveries $failures) {}

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDeliveryView);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'returned', 'discarded'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        // Only the administrator's cities (tracker B1).
        $failures = $this->inAdminCities(DeliveryFailure::query(), 'order.branch.city_id')
            ->when(isset($validated['status']), fn ($q) => $q->where('status', $validated['status']))
            ->with(['order.branch.restaurant', 'order.customer', 'driver.user', 'resolver'])
            ->orderByRaw("status = 'open' desc")
            ->orderByDesc('reported_at')
            ->paginate(min((int) ($validated['per_page'] ?? 25), 100));

        $failures->setCollection($failures->getCollection()->map(fn (DeliveryFailure $f): array => self::present($f)));

        return ApiResponse::paginated($failures);
    }

    /**
     * One failed delivery. The customer's phone number is masked here as in
     * the list (NF-169); support presses "Show number" to call them, which
     * asks the order's customer-phone route (ContactRevealController): its
     * own permission, every look audited.
     */
    public function show(Request $request, string $failure): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDeliveryView);

        $model = $this->find($failure)->load(['order.branch.restaurant', 'order.customer', 'driver.user', 'resolver']);

        return ApiResponse::data(self::present($model));
    }

    public function resolve(Request $request, string $failure): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDeliveryIntervene);

        $validated = $request->validate([
            // What happened to the food.
            'outcome' => ['required', Rule::in(['returned', 'discarded'])],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $resolved = $this->failures->resolve($this->find($failure), $validated['outcome'], $request->user(), $validated['note'] ?? null);

        return ApiResponse::data(self::present($resolved->load(['order.branch.restaurant', 'order.customer', 'driver.user', 'resolver'])));
    }

    /** The driver's photo, decrypted for the person looking; each look is audited. */
    public function evidence(Request $request, string $failure): Response
    {
        $this->requirePermission($request, Permission::AdminDeliveryView);

        return $this->failures->evidence($this->find($failure), $request->user());
    }

    private function find(string $publicId): DeliveryFailure
    {
        return $this->inAdminCities(DeliveryFailure::query(), 'order.branch.city_id')->where('public_id', $publicId)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    /**
     * The customer's phone is always masked; "Show number" asks for it.
     *
     * @return array<string, mixed>
     */
    public static function present(DeliveryFailure $failure): array
    {
        $order = $failure->order;
        $phone = $order?->customer?->getAttribute('phone');

        return [
            'id' => $failure->public_id,
            'reason' => $failure->reason,
            'customer_message' => FailedDeliveries::customerMessage($failure->reason),
            'note' => $failure->note,
            'has_photo' => $failure->evidence_path !== null,
            'lat' => $failure->lat,
            'lng' => $failure->lng,
            'food_instruction' => $failure->food_instruction,
            'reported_at' => $failure->reported_at->toIso8601String(),
            'status' => $failure->status,
            'resolution_note' => $failure->resolution_note,
            'refund_due' => $failure->refund_due,
            'resolved_at' => $failure->resolved_at?->toIso8601String(),
            'resolved_by' => $failure->resolver?->getAttribute('name'),
            'driver' => $failure->driver?->user?->getAttribute('name'),
            'order' => $order === null ? null : [
                'id' => $order->public_id,
                'reference' => $order->reference,
                'status' => $order->status->value,
                'restaurant' => $order->getRelationValue('branch')?->getRelationValue('restaurant')?->getAttribute('name'),
                'customer_name' => $order->customer?->getAttribute('name'),
                // "••••••••4567"; in full only through "Show number".
                'customer_phone' => ContactMask::phone($phone),
                'total_centimes' => $order->total_centimes,
                'payment_state' => $order->paymentState(),
            ],
        ];
    }
}
