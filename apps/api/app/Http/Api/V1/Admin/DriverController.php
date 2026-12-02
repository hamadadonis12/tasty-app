<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Drivers\DriverDocuments;
use App\Application\Drivers\KycService;
use App\Domain\Accounts\Permission;
use App\Domain\Drivers\KycStatus;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Resources\AdminDriverResource;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverDocument;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

final class DriverController extends Controller
{
    use RequiresPermission;

    public function __construct(private readonly KycService $kyc) {}

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDriverView);

        $validated = $request->validate([
            'kyc_status' => ['nullable', Rule::in(array_map(fn ($s) => $s->value, KycStatus::cases()))],
            'availability' => ['nullable', Rule::in(['online', 'offline'])],
            'search' => ['nullable', 'string', 'max:120'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $drivers = Driver::query()
            ->when(isset($validated['kyc_status']), fn ($q) => $q->where('kyc_status', $validated['kyc_status']))
            ->when(isset($validated['availability']), fn ($q) => $q->where('availability', $validated['availability']))
            ->when(isset($validated['search']), fn ($q) => $q->whereHas(
                'user',
                fn ($u) => $u->where('name', 'ilike', '%'.$validated['search'].'%')
                    ->orWhere('phone', 'ilike', '%'.$validated['search'].'%')
            ))
            ->with(['user', 'activeVehicle', 'currentLocation', 'currentDelivery.order'])
            ->orderBy('id')
            ->paginate(min((int) ($validated['per_page'] ?? 25), 100));

        $viewer = $request->user();
        $drivers->setCollection($drivers->getCollection()->map(
            fn (Driver $d): array => AdminDriverResource::make($d, $viewer)
        ));

        return ApiResponse::paginated($drivers);
    }

    public function show(Request $request, string $driver): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDriverView);

        $model = Driver::where('public_id', $driver)
            ->with(['user', 'vehicles', 'documents', 'kycEvents', 'currentLocation'])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        return ApiResponse::data(AdminDriverResource::make($model, $request->user(), detailed: true));
    }

    /**
     * Approve, reject or suspend.
     */
    public function decide(Request $request, string $driver): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDriverKycDecide);

        /*
         * Approving or rejecting is a judgement on the documents, so it needs
         * the right to see them too (audit G-157). Suspending does not.
         */
        if (in_array($request->input('decision'), ['approved', 'rejected'], true)) {
            $this->requirePermission($request, Permission::AdminDriverKycReview);
        }

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected', 'suspended', 'pending'])],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);

        $model = Driver::where('public_id', $driver)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $updated = $this->kyc->decide(
            $model,
            KycStatus::from($validated['decision']),
            $request->user(),
            $validated['reason'] ?? null,
        );

        return ApiResponse::data(
            AdminDriverResource::make($updated->load(['user', 'vehicles', 'documents', 'kycEvents']), $request->user(), detailed: true)
        );
    }

    /**
     * Open one identity document, for a reviewer.
     *
     * Behind the same permission as seeing that documents exist, and every
     * opening is audited.
     */
    public function document(Request $request, string $driver, string $document, DriverDocuments $documents): Response
    {
        $this->requirePermission($request, Permission::AdminDriverKycReview);

        $model = DriverDocument::where('public_id', $document)
            ->whereHas('driver', fn ($q) => $q->where('public_id', $driver))
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        return $documents->open($model, $request->user());
    }
}
