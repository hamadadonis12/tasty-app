<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Drivers\PayoutAccounts;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Models\DriverPayoutAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Drivers' payout accounts in the console (tracker G-121).
 *
 * The list and each driver's history show masked labels to anyone who may
 * see the roster. The full number, and the verify and refuse buttons, need
 * admin.driver.payout.verify; every look at a full number is audited.
 */
final class DriverPayoutController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function __construct(private readonly PayoutAccounts $accounts) {}

    /** Changes waiting for a check, oldest first; or every account with ?status=all. */
    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDriverView);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'verified', 'rejected', 'withdrawn', 'all'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $status = $validated['status'] ?? 'pending';

        // In the administrator's cities only (tracker B1; security review).
        $page = $this->inAdminCities(DriverPayoutAccount::query(), 'driver.city_id')
            ->with('driver.user')
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->orderBy($status === 'pending' ? 'submitted_at' : 'id', $status === 'pending' ? 'asc' : 'desc')
            ->paginate(min((int) ($validated['per_page'] ?? 25), 100));

        $page->setCollection($page->getCollection()->map(fn (DriverPayoutAccount $a): array => $this->present($a, withDriver: true)));

        return ApiResponse::paginated($page);
    }

    /** One driver's accounts, newest first, and which one is in use. */
    public function forDriver(Request $request, string $driver): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDriverView);

        $model = $this->driverOr404($driver);
        $inUse = $this->accounts->inUse($model);

        return ApiResponse::data(
            $this->accounts->history($model)->map(fn (DriverPayoutAccount $a): array => $this->present($a, $inUse))->values()->all(),
            ['in_use' => $inUse?->label],
        );
    }

    /** The full details, for checking them with the driver or the network. Audited. */
    public function reveal(Request $request, string $account): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDriverPayoutVerify);

        $model = $this->accountOr404($account);

        return ApiResponse::data($this->present($model) + [
            'details' => $this->accounts->reveal($model, $request->user()),
        ]);
    }

    public function verify(Request $request, string $account): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDriverPayoutVerify);

        return ApiResponse::data($this->present($this->accounts->verify($this->accountOr404($account), $request->user())));
    }

    public function reject(Request $request, string $account): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminDriverPayoutVerify);

        $validated = $request->validate(['reason' => ['required', 'string', 'max:255']]);

        return ApiResponse::data($this->present($this->accounts->reject($this->accountOr404($account), $request->user(), $validated['reason'])));
    }

    /** @return array<string, mixed> */
    private function present(DriverPayoutAccount $a, ?DriverPayoutAccount $inUse = null, bool $withDriver = false): array
    {
        $inUse ??= $this->accounts->inUse((int) $a->driver_id);

        return [
            'id' => $a->public_id,
            'method' => $a->method,
            'network' => $a->network,
            'label' => $a->label,
            'status' => $a->status,
            'state' => $this->accounts->stateOf($a, $inUse),
            'submitted_at' => $a->submitted_at->toIso8601String(),
            'verified_at' => $a->verified_at?->toIso8601String(),
            'usable_from' => $a->usable_from->toIso8601String(),
            'rejected_at' => $a->rejected_at?->toIso8601String(),
            'rejection_reason' => $a->rejection_reason,
        ] + ($withDriver ? [
            'driver' => [
                'id' => $a->driver?->public_id,
                'name' => $a->driver?->user?->name,
            ],
        ] : []);
    }

    private function driverOr404(string $driver): Driver
    {
        return $this->inAdminCities(Driver::query(), 'city_id')->where('public_id', $driver)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    private function accountOr404(string $account): DriverPayoutAccount
    {
        return $this->inAdminCities(DriverPayoutAccount::query(), 'driver.city_id')->where('public_id', $account)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }
}
