<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Restaurants\RestaurantContracts;
use App\Application\Restaurants\RestaurantKyc;
use App\Application\Restaurants\RestaurantPayoutAccounts;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Restaurant;
use App\Models\RestaurantContract;
use App\Models\RestaurantDocument;
use App\Models\RestaurantPayoutAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Restaurant KYC in the console (close-out A5): the review queue for papers,
 * the contract versions, and payout accounts to check.
 *
 * Permissions, until dedicated ones are added (a merge step: Permission.php
 * is being changed on other branches):
 * - papers - seeing, opening and deciding: admin.restaurant.status, the
 *   permission that switches a restaurant on, which these papers gate;
 * - contracts and payout accounts - writing, publishing, seeing a full
 *   number, verifying: admin.finance.manage. The masked list of payout
 *   accounts needs admin.restaurant.status or admin.finance.manage.
 * Every opening of a paper and every look at a full number is audited.
 */
final class RestaurantKycController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function __construct(
        private readonly RestaurantKyc $kyc,
        private readonly RestaurantContracts $contracts,
        private readonly RestaurantPayoutAccounts $payouts,
    ) {}

    // --- Papers ------------------------------------------------------------

    /**
     * The review queue: papers waiting, oldest first (`pending`); approved
     * papers that have expired or expire within 30 days (`expiring`); or
     * every paper of a status.
     */
    public function documents(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRestaurantStatus);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'expiring', 'approved', 'rejected', 'all'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $status = $validated['status'] ?? 'pending';

        // In the administrator's cities only (tracker B1; security review).
        $page = $this->inAdminCities(RestaurantDocument::query(), 'restaurant.city_id')
            ->with('restaurant')
            ->when($status === 'expiring', fn ($q) => $q->where('status', 'approved')
                ->whereNotNull('expires_on')
                ->where('expires_on', '<=', RestaurantKyc::today()->addDays(30)->toDateString())
                // Approved means in force: approving a renewal marks the old one superseded.
                ->orderBy('expires_on'))
            ->when(! in_array($status, ['expiring', 'all'], true), fn ($q) => $q->where('status', $status))
            ->orderBy($status === 'pending' ? 'created_at' : 'id', $status === 'pending' ? 'asc' : 'desc')
            ->paginate(min((int) ($validated['per_page'] ?? 25), 100));

        $page->setCollection($page->getCollection()->map(fn (RestaurantDocument $d): array => RestaurantKyc::present($d) + [
            'restaurant' => ['id' => $d->restaurant?->public_id, 'name' => $d->restaurant?->name],
        ]));

        return ApiResponse::paginated($page);
    }

    /** The file, for the reviewer. Audited. */
    public function document(Request $request, string $document): Response
    {
        $this->requirePermission($request, Permission::AdminRestaurantStatus);

        return $this->kyc->open($this->documentOr404($document), $request->user());
    }

    /** Approve (with the expiry date for an ID or health permit) or refuse with a reason. */
    public function review(Request $request, string $document): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRestaurantStatus);

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'rejected'])],
            'expires_on' => ['nullable', 'date_format:Y-m-d'],
            'reason' => ['required_if:decision,rejected', 'nullable', 'string', 'max:500'],
        ]);

        $decided = $this->kyc->review($this->documentOr404($document), $validated['decision'],
            $validated['expires_on'] ?? null, $validated['reason'] ?? null, $request->user());

        return ApiResponse::data(RestaurantKyc::present($decided));
    }

    /** One restaurant: where it stands, every paper sent, every payout account given. */
    public function restaurant(Request $request, string $restaurant): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRestaurantStatus);

        $model = $this->inAdminCities(Restaurant::query(), 'city_id')->where('public_id', $restaurant)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        $inUse = $this->payouts->inUse($model);

        return ApiResponse::data($this->kyc->overview($model) + [
            'history' => $this->kyc->history($model)->map(fn (RestaurantDocument $d): array => RestaurantKyc::present($d))->values()->all(),
            'payout_history' => $this->payouts->history($model)->map(fn (RestaurantPayoutAccount $a): array => $this->payouts->present($a, $inUse))->values()->all(),
        ]);
    }

    // --- Contracts ---------------------------------------------------------

    /** Every version, newest first; general and negotiated ones together. */
    public function contracts(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);

        $page = RestaurantContract::query()->with('restaurant')->withCount('acceptances')
            ->orderByDesc('id')->paginate(25);
        $page->setCollection($page->getCollection()->map(fn (RestaurantContract $c): array => RestaurantContracts::present($c) + [
            'acceptances' => (int) $c->getAttribute('acceptances_count'),
        ]));

        return ApiResponse::paginated($page);
    }

    /** A draft: for every restaurant, or for one (`restaurant_id`) whose terms were negotiated. */
    public function storeContract(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);

        $validated = $request->validate([
            'version' => ['required', 'string', 'max:40'],
            'title' => ['required', 'string', 'max:160'],
            'body' => ['required', 'string', 'min:20', 'max:100000'],
            'commission_bps' => ['required', 'integer', 'min:0', 'max:10000'],
            'payout_terms' => ['required', 'string', 'min:5', 'max:5000'],
            'language' => ['nullable', Rule::in(['fr', 'en', 'ln'])],
            'restaurant_id' => ['nullable', 'uuid'],
        ]);

        $restaurant = null;
        if (($validated['restaurant_id'] ?? null) !== null) {
            $restaurant = Restaurant::query()->where('public_id', $validated['restaurant_id'])
                ->firstOr(fn () => throw DomainException::of(ErrorCode::ValidationFailed, ['restaurant_id' => [__('This restaurant does not exist.')]]));
        }

        $contract = $this->contracts->draft($request->user(), [
            'version' => $validated['version'],
            'title' => $validated['title'],
            'body' => $validated['body'],
            'commission_bps' => (int) $validated['commission_bps'],
            'payout_terms' => $validated['payout_terms'],
            'language' => $validated['language'] ?? 'fr',
        ], $restaurant);

        return ApiResponse::data(RestaurantContracts::present($contract), status: 201);
    }

    /** Put a version in force; the restaurants it covers must accept it before going live. */
    public function publishContract(Request $request, string $contract): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);

        $model = RestaurantContract::query()->where('public_id', $contract)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        return ApiResponse::data(RestaurantContracts::present($this->contracts->publish($model, $request->user(), $this->kyc)));
    }

    // --- Payout accounts ---------------------------------------------------

    /** Changes waiting for a check, oldest first; or every account of a status. Masked. */
    public function payoutAccounts(Request $request): JsonResponse
    {
        if (! $request->user()?->hasPermissionTo(Permission::AdminFinanceManage->value)) {
            $this->requirePermission($request, Permission::AdminRestaurantStatus);
        }

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'verified', 'rejected', 'withdrawn', 'all'])],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $status = $validated['status'] ?? 'pending';

        $page = $this->inAdminCities(RestaurantPayoutAccount::query(), 'restaurant.city_id')
            ->with('restaurant')
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->orderBy($status === 'pending' ? 'submitted_at' : 'id', $status === 'pending' ? 'asc' : 'desc')
            ->paginate(min((int) ($validated['per_page'] ?? 25), 100));

        $page->setCollection($page->getCollection()->map(fn (RestaurantPayoutAccount $a): array => $this->payouts->present($a, $this->payouts->inUse((int) $a->restaurant_id)) + [
            'restaurant' => ['id' => $a->restaurant?->public_id, 'name' => $a->restaurant?->name],
        ]));

        return ApiResponse::paginated($page);
    }

    /** The full details, for checking them with the owner or the network. Audited. */
    public function payoutAccount(Request $request, string $account): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);

        $model = $this->accountOr404($account);

        return ApiResponse::data($this->payouts->present($model, $this->payouts->inUse((int) $model->restaurant_id)) + [
            'restaurant' => ['id' => $model->restaurant?->public_id, 'name' => $model->restaurant?->name],
            'details' => $this->payouts->reveal($model, $request->user()),
        ]);
    }

    public function verifyPayoutAccount(Request $request, string $account): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);

        $model = $this->payouts->verify($this->accountOr404($account), $request->user());

        return ApiResponse::data($this->payouts->present($model, $this->payouts->inUse((int) $model->restaurant_id)));
    }

    public function rejectPayoutAccount(Request $request, string $account): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);

        $validated = $request->validate(['reason' => ['required', 'string', 'max:255']]);
        $model = $this->payouts->reject($this->accountOr404($account), $request->user(), $validated['reason'], $this->kyc);

        return ApiResponse::data($this->payouts->present($model, $this->payouts->inUse((int) $model->restaurant_id)));
    }

    private function documentOr404(string $document): RestaurantDocument
    {
        // Papers of a restaurant elsewhere are "not found" to an
        // administrator limited to cities (tracker B1; security review).
        return $this->inAdminCities(RestaurantDocument::query(), 'restaurant.city_id')->where('public_id', $document)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    private function accountOr404(string $account): RestaurantPayoutAccount
    {
        return $this->inAdminCities(RestaurantPayoutAccount::query(), 'restaurant.city_id')->where('public_id', $account)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }
}
