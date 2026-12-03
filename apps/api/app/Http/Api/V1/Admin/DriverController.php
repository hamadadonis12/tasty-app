<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Drivers\DocumentExpiry;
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
use Carbon\CarbonImmutable;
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

    /**
     * Approve or reject one document, with its expiry date (audit G-121):
     * a renewal from an approved driver, or a corrected date.
     */
    public function reviewDocument(Request $request, string $driver, string $document, DriverDocuments $documents): JsonResponse
    {
        // Judging papers needs both: seeing them, and deciding on them.
        $this->requirePermission($request, Permission::AdminDriverKycReview);
        $this->requirePermission($request, Permission::AdminDriverKycDecide);

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'note' => ['required_if:decision,rejected', 'nullable', 'string', 'max:255'],
        ]);

        $model = DriverDocument::where('public_id', $document)
            ->whereHas('driver', fn ($q) => $q->where('public_id', $driver))
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $reviewed = $documents->review($model, $validated['decision'], $validated['expires_on'] ?? null, $validated['note'] ?? null, $request->user());

        return ApiResponse::data([
            'id' => $reviewed->public_id,
            'type' => $reviewed->type,
            'status' => $reviewed->status,
            'expires_on' => $reviewed->getAttribute('expires_on')?->format('Y-m-d'),
        ]);
    }

    /**
     * Documents that expire soon or have expired (audit G-121): the list an
     * operator works from to chase renewals before drivers fall off the road.
     */
    public function expiringDocuments(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDriverView);

        $validated = $request->validate([
            'within_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);

        $today = DocumentExpiry::today();
        $until = $today->addDays((int) ($validated['within_days'] ?? 30));

        $rows = DriverDocument::query()
            ->where('status', 'approved')
            ->whereNotNull('expires_on')
            ->where('expires_on', '<=', $until->toDateString())
            ->with('driver.user')
            ->orderBy('expires_on')
            ->limit(500)
            ->get()
            ->map(function (DriverDocument $d) use ($today): array {
                $date = CarbonImmutable::parse($d->getAttribute('expires_on')->format('Y-m-d'), 'Africa/Kinshasa');
                $driver = $d->getRelationValue('driver');

                return [
                    'document_id' => $d->public_id,
                    'type' => $d->type,
                    'expires_on' => $date->toDateString(),
                    'days_left' => (int) $today->diffInDays($date, false),
                    'expired' => $date->lt($today),
                    'required' => in_array($d->type, DocumentExpiry::requiredExpiring(), true),
                    'renewal_pending' => DriverDocument::query()->where('driver_id', $d->driver_id)
                        ->where('type', $d->type)->where('status', 'pending')->exists(),
                    'driver' => $driver instanceof Driver ? [
                        'id' => $driver->public_id,
                        'name' => $driver->user?->getAttribute('name'),
                        'availability' => $driver->availability,
                    ] : null,
                ];
            })->values()->all();

        return ApiResponse::data($rows, meta: [
            'within_days' => (int) ($validated['within_days'] ?? 30),
            'expired' => collect($rows)->where('expired', true)->count(),
        ]);
    }
}
