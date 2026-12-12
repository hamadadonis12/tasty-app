<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Risk\RiskRules;
use App\Application\Settings\PlatformSettings;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\RiskFlag;
use App\Support\Security\ContactMask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Fraud and risk flags, their thresholds, and held orders (audit G-118).
 */
final class RiskController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public function __construct(
        private readonly RiskRules $risk,
        private readonly PlatformSettings $settings,
    ) {}

    public function flags(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRiskManage);

        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'cleared', 'confirmed'])],
            'rule' => ['nullable', Rule::in(RiskRules::RULES)],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $flags = RiskFlag::query()
            ->when(isset($validated['status']), fn ($q) => $q->where('status', $validated['status']))
            ->when(isset($validated['rule']), fn ($q) => $q->where('rule', $validated['rule']))
            ->with(['customer', 'driver.user', 'order', 'resolver'])
            ->orderByRaw("status = 'open' desc")
            ->orderByDesc('updated_at')
            ->paginate(min((int) ($validated['per_page'] ?? 25), 100));

        $flags->setCollection($flags->getCollection()->map(fn (RiskFlag $flag): array => self::present($flag)));

        return ApiResponse::paginated($flags, [
            'open' => RiskFlag::query()->where('status', 'open')->count(),
            'orders_on_hold' => Order::query()->whereNotNull('risk_hold_at')->whereNull('risk_released_at')
                ->whereNotIn('status', ['delivered', 'cancelled'])->count(),
        ]);
    }

    public function resolve(Request $request, string $flag): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRiskManage);

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['cleared', 'confirmed'])],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $model = RiskFlag::query()->where('public_id', $flag)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $resolved = $this->risk->resolve($model, $validated['decision'], $request->user(), $validated['note'] ?? null);

        return ApiResponse::data(self::present($resolved->load(['customer', 'driver.user', 'order', 'resolver'])));
    }

    public function releaseHold(Request $request, string $order): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRiskManage);

        $validated = $request->validate(['note' => ['nullable', 'string', 'max:500']]);

        $model = $this->inAdminCities(Order::query(), 'branch.city_id')->where('public_id', $order)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $released = $this->risk->release($model, $request->user(), $validated['note'] ?? null);

        return ApiResponse::data([
            'id' => $released->public_id,
            'on_risk_hold' => $released->isOnRiskHold(),
            'released_at' => $released->getAttribute('risk_released_at')?->toIso8601String(),
        ]);
    }

    public function settings(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRiskManage);

        return ApiResponse::data($this->risk->thresholds());
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminRiskManage);

        $validated = $request->validate([
            'hold_before_dispatch' => ['sometimes', 'boolean'],
            'failed_handover.enabled' => ['sometimes', 'boolean'],
            'failed_handover.count' => ['sometimes', 'integer', 'between:2,100'],
            'failed_handover.window_hours' => ['sometimes', 'integer', 'between:1,720'],
            'cancellations.enabled' => ['sometimes', 'boolean'],
            'cancellations.count' => ['sometimes', 'integer', 'between:2,100'],
            'cancellations.window_days' => ['sometimes', 'integer', 'between:1,365'],
            'new_account_cash.enabled' => ['sometimes', 'boolean'],
            'new_account_cash.account_age_days' => ['sometimes', 'integer', 'between:1,365'],
            'new_account_cash.order_total_centimes' => ['sometimes', 'integer', 'min:100', 'max:100000000000'],
            'shared_device.enabled' => ['sometimes', 'boolean'],
            'shared_device.accounts' => ['sometimes', 'integer', 'between:2,100'],
        ]);

        // Typed as the defaults are, so "5" from a form is stored as 5.
        $typed = self::typed($validated, (array) config('risk'));

        return ApiResponse::data($this->settings->put('risk', (array) config('risk'), $typed, $request->user()));
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $defaults
     * @return array<string, mixed>
     */
    private static function typed(array $values, array $defaults): array
    {
        $out = [];

        foreach ($values as $key => $value) {
            $default = $defaults[$key] ?? null;

            $out[$key] = match (true) {
                is_array($value) => self::typed($value, is_array($default) ? $default : []),
                is_bool($default) => (bool) $value,
                is_int($default) => (int) $value,
                default => $value,
            };
        }

        return $out;
    }

    /** @return array<string, mixed> */
    private static function present(RiskFlag $flag): array
    {
        $order = $flag->order;

        return [
            'id' => $flag->public_id,
            'rule' => $flag->rule,
            'subject_type' => $flag->subject_type,
            'details' => $flag->details,
            'status' => $flag->status,
            'customer' => $flag->customer === null ? null : [
                // The customer's page, where the full number is shown (audited).
                'id' => (string) $flag->customer->getAttribute('public_id'),
                'name' => $flag->customer->getAttribute('name'),
                // Masked as in every list (NF-169): "••••••••4567".
                'phone' => ContactMask::phone($flag->customer->getAttribute('phone')),
                'joined_at' => $flag->customer->getAttribute('created_at')?->toIso8601String(),
            ],
            'driver' => $flag->driver === null ? null : [
                'id' => $flag->driver->public_id,
                'name' => $flag->driver->user?->getAttribute('name'),
            ],
            'order' => $order === null ? null : [
                'id' => $order->public_id,
                'reference' => $order->reference,
                'status' => $order->status->value,
                'total_centimes' => $order->total_centimes,
                'on_risk_hold' => $order->isOnRiskHold(),
            ],
            'resolution_note' => $flag->resolution_note,
            'resolved_by' => $flag->resolver?->getAttribute('name'),
            'resolved_at' => $flag->resolved_at?->toIso8601String(),
            'raised_at' => $flag->created_at?->toIso8601String(),
            'updated_at' => $flag->updated_at?->toIso8601String(),
        ];
    }
}
