<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Growth\PlusMembership;
use App\Application\Growth\PlusPlans;
use App\Application\Growth\PlusSettings;
use App\Domain\Accounts\Permission;
use App\Domain\Customers\PhoneNumber;
use App\Domain\Customers\PlusCharges;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\PlusPlan;
use App\Models\PlusSubscription;
use App\Support\Localized;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * The console's TastyLife Plus page (docs/ops/tastylife-plus.md): plans
 * (price, length, benefits), the members (give a trial or a gift, extend,
 * cancel) and the switches (paying on or off, reminders, grace days).
 * Every change is in the audit trail.
 */
final class PlusController extends Controller
{
    use RequiresPermission;

    public function __construct(
        private readonly PlusPlans $plans,
        private readonly PlusMembership $membership,
        private readonly PlusSettings $settings,
    ) {}

    public function plans(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);

        return ApiResponse::data(PlusPlan::query()->orderBy('sort')->orderBy('id')->get()
            ->map(fn (PlusPlan $p): array => $this->plans->forAdmin($p))->values()->all());
    }

    public function storePlan(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);
        $validated = $request->validate($this->planRules(creating: true));

        $plan = $this->plans->create($validated, $request->user());

        return ApiResponse::data($this->plans->forAdmin($plan), status: 201);
    }

    public function updatePlan(Request $request, string $plan): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);
        // The rules name the plan by its public id, so checking them needs no
        // query (and an id that is not one is refused before any).
        if (! Str::isUuid($plan)) {
            throw DomainException::of(ErrorCode::NotFound);
        }
        $validated = $request->validate($this->planRules(creating: false, except: $plan));
        $record = PlusPlan::query()->where('public_id', $plan)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        return ApiResponse::data($this->plans->forAdmin($this->plans->update($record, $validated, $request->user())));
    }

    public function settings(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);

        return ApiResponse::data($this->presentSettings($this->settings->all()));
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);
        $validated = $request->validate([
            'payments_enabled' => ['sometimes', 'boolean'],
            'reminder_days' => ['sometimes', 'integer', 'min:0', 'max:14'],
            'renewal_grace_days' => ['sometimes', 'integer', 'min:0', 'max:14'],
            'payment_wait_minutes' => ['sometimes', 'integer', 'min:5', 'max:1440'],
            'trial_days' => ['sometimes', 'integer', 'min:0', 'max:60'],
        ]);

        return ApiResponse::data($this->presentSettings($this->settings->save($validated, $request->user())));
    }

    /**
     * Members, newest first. `status`: live (giving benefits now, the
     * default), pending, ended or all.
     */
    public function subscribers(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['live', 'pending', 'ended', 'all'])],
            'customer_id' => ['nullable', 'uuid'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $status = $validated['status'] ?? 'live';
        $page = PlusSubscription::query()
            ->with(['plan', 'customer:id,public_id,name'])
            ->when($status === 'live', fn ($q) => $q->where('status', PlusSubscription::ACTIVE))
            ->when($status === 'pending', fn ($q) => $q->where('status', PlusSubscription::PENDING_PAYMENT))
            ->when($status === 'ended', fn ($q) => $q->whereIn('status', [PlusSubscription::EXPIRED, PlusSubscription::FAILED]))
            ->when(isset($validated['customer_id']), fn ($q) => $q->whereIn('customer_id', Customer::query()->select('id')->where('public_id', $validated['customer_id'])))
            ->orderByDesc('id')
            ->paginate(min((int) ($validated['per_page'] ?? 50), 100));

        $page->setCollection($page->getCollection()->map(fn (PlusSubscription $s): array => $this->subscription($s)));

        return ApiResponse::paginated($page, meta: [
            'counts' => [
                'live' => PlusSubscription::query()->where('status', PlusSubscription::ACTIVE)->count(),
                'pending' => PlusSubscription::query()->where('status', PlusSubscription::PENDING_PAYMENT)->count(),
            ],
        ]);
    }

    /** Give Plus: a trial or a gift, to a customer found by id or phone number. */
    public function grant(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);
        $validated = $request->validate([
            'customer_id' => ['required_without:phone', 'nullable', 'uuid'],
            'phone' => ['required_without:customer_id', 'nullable', 'string', 'max:32'],
            'plan_id' => ['required', 'uuid'],
            'source' => ['required', Rule::in([PlusSubscription::TRIAL, PlusSubscription::GIFT])],
            'ends_at' => ['required', 'date', 'after:now'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $customer = $this->findCustomer($validated['customer_id'] ?? null, $validated['phone'] ?? null);
        $plan = PlusPlan::query()->where('public_id', $validated['plan_id'])->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $sub = $this->membership->grant($customer, $plan, $validated['source'], CarbonImmutable::parse((string) $validated['ends_at']), $request->user(), $validated['note'] ?? null);

        return ApiResponse::data($this->subscription($sub->load(['plan', 'customer:id,public_id,name'])), status: 201);
    }

    public function extend(Request $request, string $subscription): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);
        $validated = $request->validate([
            'ends_at' => ['required', 'date', 'after:now'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $sub = $this->membership->extend($this->find($subscription), CarbonImmutable::parse((string) $validated['ends_at']), $request->user(), $validated['note'] ?? null);

        return ApiResponse::data($this->subscription($sub->load(['plan', 'customer:id,public_id,name'])));
    }

    /** Cancel: at the end of the period (default), or at once. */
    public function cancel(Request $request, string $subscription): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);
        $validated = $request->validate([
            'immediately' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
        ]);

        $sub = $this->membership->cancel($this->find($subscription), $request->user(), (bool) ($validated['immediately'] ?? false), $validated['reason']);

        return ApiResponse::data($this->subscription($sub->load(['plan', 'customer:id,public_id,name'])));
    }

    /** @return array<string, mixed> */
    private function subscription(PlusSubscription $s): array
    {
        $plan = $s->getRelationValue('plan');
        $customer = $s->getRelationValue('customer');

        return [
            'id' => $s->public_id,
            'customer' => $customer === null ? null : ['id' => $customer->public_id, 'name' => $customer->getAttribute('name')],
            'plan' => $plan === null ? null : ['id' => $plan->public_id, 'name' => $plan->getAttribute('name_en'), 'code' => $plan->getAttribute('code')],
            'status' => $s->status,
            'live' => $this->membership->isLive($s),
            'source' => $s->source,
            'starts_at' => $s->starts_at?->toIso8601String(),
            'ends_at' => $s->ends_at?->toIso8601String(),
            'cancelled' => $s->cancel_at_period_end,
            'end_reason' => $s->end_reason,
            'price_minor' => $s->price_minor,
            'currency' => $s->currency,
            'note' => $s->note,
            'created_at' => $s->created_at->toIso8601String(),
        ];
    }

    /**
     * @param  array{payments_enabled: bool, reminder_days: int, renewal_grace_days: int, payment_wait_minutes: int, trial_days: int}  $settings
     * @return array<string, mixed>
     */
    private function presentSettings(array $settings): array
    {
        return $settings + [
            // Whether a mobile-money provider is connected at all: paying
            // stays "Coming soon" in the app until it is, whatever the switch.
            'provider_connected' => app(PlusCharges::class)->available(),
        ];
    }

    private function find(string $publicId): PlusSubscription
    {
        return PlusSubscription::query()->where('public_id', $publicId)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    private function findCustomer(?string $id, ?string $phone): Customer
    {
        if ($id !== null) {
            return Customer::query()->where('public_id', $id)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        }

        try {
            $e164 = PhoneNumber::parse((string) $phone)->e164;
        } catch (Throwable) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['phone' => [__('Enter a valid phone number.')]]);
        }

        return Customer::query()->wherePhone($e164)->firstOr(fn () => throw DomainException::of(ErrorCode::ValidationFailed, [
            'phone' => [__('No customer has this phone number.')],
        ]));
    }

    /** @return array<string, mixed> */
    private function planRules(bool $creating, ?string $except = null): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'code' => [$required, 'string', 'min:2', 'max:40', 'regex:/^[a-z0-9_-]+$/', Rule::unique('plus_plans', 'code')->ignore($except, 'public_id')],
            'name_en' => [$required, 'string', 'min:2', 'max:80'],
            'name_fr' => [$required, 'string', 'min:2', 'max:80'],
            'description_en' => ['sometimes', 'nullable', 'string', 'max:500'],
            'description_fr' => ['sometimes', 'nullable', 'string', 'max:500'],
            ...Localized::rules(['name' => 80, 'description' => 500]),
            'price_minor' => [$required, 'integer', 'min:0', 'max:100000000'],
            'currency' => [$required, Rule::in(Currency::codes())],
            'period_days' => [$required, 'integer', 'min:1', 'max:366'],
            'active' => ['sometimes', 'boolean'],
            'sort' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'benefits' => ['sometimes', 'array'],
            'benefits.free_delivery' => ['sometimes', 'array'],
            'benefits.free_delivery.enabled' => ['sometimes', 'boolean'],
            'benefits.free_delivery.min_order_minor' => ['sometimes', 'integer', 'min:0', 'max:100000000'],
            'benefits.free_delivery.city_ids' => ['sometimes', 'array'],
            'benefits.free_delivery.city_ids.*' => ['uuid', 'exists:cities,public_id'],
            'benefits.free_delivery.zone_ids' => ['sometimes', 'array'],
            'benefits.free_delivery.zone_ids.*' => ['uuid', 'exists:delivery_zones,public_id'],
            'benefits.free_delivery.max_per_month' => ['sometimes', 'integer', 'min:0', 'max:1000'],
            'benefits.free_delivery.waive' => ['sometimes', 'array'],
            'benefits.free_delivery.waive.delivery' => ['sometimes', 'boolean'],
            'benefits.free_delivery.waive.small_order' => ['sometimes', 'boolean'],
            'benefits.free_delivery.waive.busy' => ['sometimes', 'boolean'],
            'benefits.points_multiplier_percent' => ['sometimes', 'nullable', 'integer', 'min:100', 'max:500'],
            'benefits.other_perks' => ['sometimes', 'boolean'],
            'benefits.perks_en' => ['sometimes', 'nullable', 'string', 'max:200'],
            'benefits.perks_fr' => ['sometimes', 'nullable', 'string', 'max:200'],
        ];
    }
}
