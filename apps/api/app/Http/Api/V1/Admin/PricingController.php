<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Cities\CityDemand;
use App\Application\Customers\CatalogueCache;
use App\Application\Pricing\BusyTimePricing;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\BusyFeeRule;
use App\Models\City;
use App\Models\DeliveryFeeRule;
use App\Models\DeliveryZone;
use App\Models\TaxRate;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Delivery fee rules and tax rates, set by administrators (audit G-115).
 *
 * Every change is written to the audit trail with the rule as it was before
 * and after. Orders keep the amounts they were charged, so a change here
 * never rewrites an old receipt; quotes already given keep their price for
 * their few minutes (audit G-119).
 */
final class PricingController extends Controller
{
    use RequiresPermission;

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPricingManage);

        return ApiResponse::data([
            'fee_rules' => DeliveryFeeRule::query()->with('deliveryZone')
                ->orderByDesc('active')->orderByRaw('delivery_zone_id is not null')->orderBy('name')
                ->get()->map(fn (DeliveryFeeRule $r): array => self::rule($r))->values()->all(),
            'tax_rates' => TaxRate::query()->orderByDesc('active')->orderBy('country_code')->orderBy('city')
                ->get()->map(fn (TaxRate $t): array => self::rate($t))->values()->all(),
            'zones' => DeliveryZone::query()->orderBy('name')->get()
                ->map(fn (DeliveryZone $z): array => ['id' => $z->public_id, 'name' => $z->name, 'active' => (bool) $z->active])
                ->values()->all(),
            // Busy-time delivery fee (tracker G-124, #59).
            'busy_fee_rules' => BusyFeeRule::query()->with('city')
                ->orderByDesc('active')->orderBy('name')
                ->get()->map(fn (BusyFeeRule $r): array => self::busyRule($r))->values()->all(),
            'cities' => City::query()->orderBy('name')->get()->map(fn (City $c): array => [
                'id' => $c->getAttribute('public_id'),
                'name' => $c->getAttribute('name'),
                'timezone' => $c->getAttribute('timezone'),
                'currency' => $c->getAttribute('currency'),
                // How busy it is now, as dispatch last measured it (null: no reading).
                'demand' => app(CityDemand::class)->latest((int) $c->getKey()),
            ])->values()->all(),
            // What applies where no rule is set, so the console can say so.
            'fallback' => [
                'base_fee_centimes' => (int) config('orders.delivery_fee_base_centimes'),
                'per_ring_centimes' => (int) config('orders.delivery_fee_per_ring_centimes'),
                'max_fee_centimes' => (int) config('orders.delivery_fee_max_centimes'),
            ],
        ]);
    }

    public function storeRule(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPricingManage);

        $validated = $request->validate(self::ruleRules(creating: true));
        $zoneId = $this->zoneId($validated['zone_id'] ?? null);

        $rule = $this->saving(function () use ($validated, $zoneId, $request): DeliveryFeeRule {
            $rule = DeliveryFeeRule::create(self::ruleAttributes($validated) + [
                'delivery_zone_id' => $zoneId,
                'updated_by' => $request->user()->id,
            ]);

            $this->audit->record('pricing.fee_rule.created', $rule, $request->user(), after: self::rule($rule));

            return $rule;
        });

        return ApiResponse::data(self::rule($rule->load('deliveryZone')), status: 201);
    }

    public function updateRule(Request $request, string $rule): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPricingManage);

        $validated = $request->validate(self::ruleRules(creating: false));
        $model = DeliveryFeeRule::query()->where('public_id', $rule)->with('deliveryZone')
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $updated = $this->saving(function () use ($validated, $model, $request): DeliveryFeeRule {
            $before = self::rule($model);
            $model->forceFill(self::ruleAttributes($validated) + ['updated_by' => $request->user()->id])->save();
            $after = self::rule($model->fresh(['deliveryZone']) ?? $model);

            $this->audit->record('pricing.fee_rule.updated', $model, $request->user(), before: $before, after: $after);

            return $model;
        });

        return ApiResponse::data(self::rule($updated->fresh(['deliveryZone']) ?? $updated));
    }

    /**
     * Delete a fee rule that is switched off (staging report, S22). A rule in
     * use is switched off first, so deleting never changes what customers
     * pay. Nothing else points at a rule: past orders keep the fee they
     * were quoted. Audited, with what the rule was.
     */
    public function destroyRule(Request $request, string $rule): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPricingManage);

        $model = DeliveryFeeRule::query()->where('public_id', $rule)->with('deliveryZone')
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        if ((bool) $model->getAttribute('active')) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'rule' => [__('Switch this fee rule off before deleting it.')],
            ]);
        }

        DB::transaction(function () use ($model, $request): void {
            $this->audit->record('pricing.fee_rule.deleted', $model, $request->user(), before: self::rule($model));
            $model->delete();
        });

        return ApiResponse::noContent();
    }

    public function storeRate(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPricingManage);

        $validated = $request->validate(self::rateRules(creating: true));

        $rate = $this->saving(function () use ($validated, $request): TaxRate {
            $rate = TaxRate::create(self::rateAttributes($validated) + ['updated_by' => $request->user()->id]);
            $this->audit->record('pricing.tax_rate.created', $rate, $request->user(), after: self::rate($rate));

            return $rate;
        });

        return ApiResponse::data(self::rate($rate), status: 201);
    }

    public function updateRate(Request $request, string $rate): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPricingManage);

        $validated = $request->validate(self::rateRules(creating: false));
        $model = TaxRate::query()->where('public_id', $rate)
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $updated = $this->saving(function () use ($validated, $model, $request): TaxRate {
            $before = self::rate($model);
            $model->forceFill(self::rateAttributes($validated) + ['updated_by' => $request->user()->id])->save();
            $this->audit->record('pricing.tax_rate.updated', $model, $request->user(), before: $before, after: self::rate($model));

            return $model;
        });

        return ApiResponse::data(self::rate($updated));
    }

    public function storeBusyRule(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPricingManage);

        $validated = $request->validate(self::busyRuleRules(creating: true));
        $attributes = self::busyRuleAttributes($validated);
        self::requireTrigger($attributes);

        $rule = $this->saving(function () use ($attributes, $request): BusyFeeRule {
            $rule = BusyFeeRule::create($attributes + ['updated_by' => $request->user()->id]);
            $this->audit->record('pricing.busy_fee_rule.created', $rule, $request->user(), after: self::busyRule($rule));

            return $rule;
        });

        return ApiResponse::data(self::busyRule($rule->load('city')), status: 201);
    }

    public function updateBusyRule(Request $request, string $rule): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPricingManage);

        $validated = $request->validate(self::busyRuleRules(creating: false));
        $model = BusyFeeRule::query()->where('public_id', $rule)->with('city')
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        $attributes = self::busyRuleAttributes($validated);
        $probe = (clone $model)->forceFill($attributes);
        self::requireTrigger($probe->getAttributes());

        $updated = $this->saving(function () use ($attributes, $model, $request): BusyFeeRule {
            $before = self::busyRule($model);
            $model->forceFill($attributes + ['updated_by' => $request->user()->id])->save();
            $this->audit->record('pricing.busy_fee_rule.updated', $model, $request->user(), before: $before, after: self::busyRule($model->fresh(['city']) ?? $model));

            return $model;
        });

        return ApiResponse::data(self::busyRule($updated->fresh(['city']) ?? $updated));
    }

    /**
     * What a busy-time rule would charge, before it is saved (tracker G-124).
     *
     * Takes the rule as the form holds it, a moment, a delivery fee and,
     * optionally, a demand to imagine (orders waiting, drivers online). Without
     * a demand, the city's last measured one is used.
     */
    public function previewBusyRule(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminPricingManage);

        $validated = $request->validate(self::busyRuleRules(creating: true) + [
            'at' => ['nullable', 'date'],
            'delivery_fee_centimes' => ['required', 'integer', 'min:0', 'max:100000000'],
            'order_currency' => ['nullable', 'in:'.implode(',', Currency::codes())],
            'waiting_orders' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'online_drivers' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]);

        $attributes = self::busyRuleAttributes($validated);
        self::requireTrigger($attributes);
        // Unsaved, so the table's defaults are filled in here.
        $rule = new BusyFeeRule($attributes + ['demand_min_waiting' => 3, 'driver_share_basis_points' => 0, 'currency' => 'CDF']);
        $city = $rule->city_id === null ? null : City::query()->find($rule->city_id);
        $at = isset($validated['at']) ? Carbon::parse((string) $validated['at']) : now();

        $demand = isset($validated['waiting_orders'], $validated['online_drivers'])
            ? ['waiting' => (int) $validated['waiting_orders'], 'online' => (int) $validated['online_drivers']]
            : ($city === null ? null : app(CityDemand::class)->latest((int) $city->getKey()));

        $pricing = app(BusyTimePricing::class);
        $reason = BusyTimePricing::reasonFor($rule, $at, $city, $demand);
        $currency = Currency::from((string) ($validated['order_currency'] ?? $rule->getAttribute('currency') ?? 'CDF'));
        $amount = $reason === null ? 0 : $pricing->amountFor($rule, (int) $validated['delivery_fee_centimes'], $currency);

        return ApiResponse::data([
            'applies' => $reason !== null,
            'reason' => $reason,
            'at' => $at->toIso8601String(),
            'demand' => $demand,
            'currency' => $currency->value,
            'delivery_fee_centimes' => (int) $validated['delivery_fee_centimes'],
            'busy_fee_centimes' => $amount,
            'driver_share_centimes' => BusyTimePricing::shareOf($amount, (int) $rule->getAttribute('driver_share_basis_points')),
            'customer_pays_centimes' => (int) $validated['delivery_fee_centimes'] + $amount,
        ]);
    }

    /** @return array<string, array<int, string>> */
    private static function busyRuleRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:120'],
            'city_id' => ['nullable', 'uuid'],
            'days' => ['nullable', 'array', 'max:7'],
            'days.*' => ['integer', 'between:0,6', 'distinct'],
            'starts_at' => ['nullable', 'date_format:H:i', 'required_with:days'],
            'ends_at' => ['nullable', 'date_format:H:i', 'required_with:days', 'different:starts_at'],
            'demand_ratio_basis_points' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'demand_min_waiting' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'surcharge_type' => [$required, 'in:'.BusyFeeRule::FIXED.','.BusyFeeRule::PERCENT],
            'surcharge_value' => [$required, 'integer', 'min:0', 'max:100000000'],
            'max_surcharge_centimes' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'currency' => ['nullable', 'in:'.implode(',', Currency::codes())],
            'driver_share_basis_points' => ['sometimes', 'integer', 'between:0,10000'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private static function busyRuleAttributes(array $validated): array
    {
        $attributes = [];

        foreach (['name', 'starts_at', 'ends_at', 'demand_ratio_basis_points', 'demand_min_waiting', 'surcharge_type',
            'surcharge_value', 'max_surcharge_centimes', 'currency', 'driver_share_basis_points', 'active'] as $key) {
            if (array_key_exists($key, $validated) && ! ($key === 'currency' && $validated[$key] === null)) {
                $attributes[$key] = $validated[$key];
            }
        }

        if (array_key_exists('days', $validated)) {
            $days = array_values(array_unique(array_map('intval', (array) ($validated['days'] ?? []))));
            sort($days);
            $attributes['days'] = $days === [] ? null : $days;
        }

        if (array_key_exists('city_id', $validated)) {
            $attributes['city_id'] = $validated['city_id'] === null ? null : (City::query()->where('public_id', $validated['city_id'])->value('id')
                ?? throw DomainException::of(ErrorCode::ValidationFailed, ['city_id' => [__('That city does not exist.')]]));
        }

        if (($attributes['surcharge_type'] ?? null) === BusyFeeRule::PERCENT && (int) ($attributes['surcharge_value'] ?? 0) > 100000) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['surcharge_value' => [__('A percentage surcharge can be at most 1000%.')]]);
        }

        return $attributes;
    }

    /**
     * A rule needs a period or a demand trigger: one with neither would
     * charge every delivery, which is a price rise, not busy-time pricing.
     *
     * @param  array<string, mixed>  $attributes
     */
    private static function requireTrigger(array $attributes): void
    {
        $days = $attributes['days'] ?? null;
        $period = ! empty($days) && ! empty($attributes['starts_at']) && ! empty($attributes['ends_at']);

        if (! $period && empty($attributes['demand_ratio_basis_points'])) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'days' => [__('Choose busy days and hours, a demand level, or both.')],
            ]);
        }
    }

    /** @return array<string, mixed> */
    private static function busyRule(BusyFeeRule $rule): array
    {
        $city = $rule->city_id === null ? null : $rule->city;

        return [
            'id' => $rule->public_id,
            'name' => $rule->name,
            'city' => $city === null ? null : ['id' => $city->getAttribute('public_id'), 'name' => $city->getAttribute('name')],
            'days' => $rule->days,
            'starts_at' => $rule->starts_at === null ? null : substr((string) $rule->starts_at, 0, 5),
            'ends_at' => $rule->ends_at === null ? null : substr((string) $rule->ends_at, 0, 5),
            'demand_ratio_basis_points' => $rule->demand_ratio_basis_points,
            'demand_min_waiting' => (int) ($rule->getAttribute('demand_min_waiting') ?? 3),
            'surcharge_type' => $rule->surcharge_type,
            'surcharge_value' => (int) $rule->surcharge_value,
            'max_surcharge_centimes' => $rule->max_surcharge_centimes,
            'currency' => (string) ($rule->getAttribute('currency') ?? 'CDF'),
            'driver_share_basis_points' => (int) ($rule->getAttribute('driver_share_basis_points') ?? 0),
            'active' => (bool) ($rule->getAttribute('active') ?? true),
            'updated_at' => $rule->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $write
     * @return T
     */
    private function saving(callable $write): mixed
    {
        try {
            $result = DB::transaction($write);
        } catch (UniqueConstraintViolationException) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'active' => [__('Another active rule already covers this. Switch that one off first.')],
            ]);
        }

        // Menus show delivery fees: guests' cached copies must see the change.
        app(CatalogueCache::class)->bump();

        return $result;
    }

    private function zoneId(?string $publicId): ?int
    {
        if ($publicId === null) {
            return null;
        }

        $id = DeliveryZone::query()->where('public_id', $publicId)->value('id');

        if ($id === null) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['zone_id' => [__('That delivery zone does not exist.')]]);
        }

        return (int) $id;
    }

    /** @return array<string, array<int, string>> */
    private static function ruleRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'max:120'],
            'zone_id' => ['nullable', 'uuid'],
            'base_fee_centimes' => [$required, 'integer', 'min:0', 'max:100000000'],
            'per_ring_centimes' => [$required, 'integer', 'min:0', 'max:100000000'],
            'max_fee_centimes' => ['nullable', 'integer', 'min:0', 'max:100000000'],
            'distance_bands' => ['nullable', 'array', 'max:20'],
            'distance_bands.*.up_to_rings' => ['required', 'integer', 'min:0', 'max:200', 'distinct'],
            'distance_bands.*.fee_centimes' => ['required', 'integer', 'min:0', 'max:100000000'],
            'minimum_order_centimes' => ['nullable', 'integer', 'min:0', 'max:10000000000'],
            'small_order_threshold_centimes' => ['nullable', 'integer', 'min:0', 'max:10000000000', 'required_with:small_order_fee_centimes'],
            'small_order_fee_centimes' => ['nullable', 'integer', 'min:0', 'max:100000000', 'required_with:small_order_threshold_centimes'],
            // The money the amounts above are in (audit G-40). Orders in
            // another currency get them converted at the administrators' rate.
            'currency' => ['nullable', 'in:'.implode(',', Currency::codes())],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private static function ruleAttributes(array $validated): array
    {
        $attributes = [];

        foreach (['name', 'base_fee_centimes', 'per_ring_centimes', 'max_fee_centimes', 'minimum_order_centimes',
            'small_order_threshold_centimes', 'small_order_fee_centimes', 'currency', 'active'] as $key) {
            // No currency given keeps the rule's own (francs for a new one).
            if (array_key_exists($key, $validated) && ! ($key === 'currency' && $validated[$key] === null)) {
                $attributes[$key] = $validated[$key];
            }
        }

        if (array_key_exists('distance_bands', $validated)) {
            $bands = array_map(fn (array $b): array => [
                'up_to_rings' => (int) $b['up_to_rings'],
                'fee_centimes' => (int) $b['fee_centimes'],
            ], (array) ($validated['distance_bands'] ?? []));
            usort($bands, fn (array $a, array $b): int => $a['up_to_rings'] <=> $b['up_to_rings']);
            $attributes['distance_bands'] = $bands === [] ? null : $bands;
        }

        return $attributes;
    }

    /** @return array<string, array<int, string>> */
    private static function rateRules(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'country_code' => [$required, 'string', 'size:2', 'alpha'],
            'city' => ['nullable', 'string', 'max:120'],
            'label' => [$required, 'string', 'max:60'],
            'rate_basis_points' => [$required, 'integer', 'between:0,10000'],
            'inclusive' => ['sometimes', 'boolean'],
            'applies_to_fees' => ['sometimes', 'boolean'],
            'active' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private static function rateAttributes(array $validated): array
    {
        $attributes = [];

        foreach (['label', 'rate_basis_points', 'inclusive', 'applies_to_fees', 'active'] as $key) {
            if (array_key_exists($key, $validated)) {
                $attributes[$key] = $validated[$key];
            }
        }

        if (array_key_exists('country_code', $validated)) {
            $attributes['country_code'] = strtoupper((string) $validated['country_code']);
        }

        if (array_key_exists('city', $validated)) {
            $city = trim((string) $validated['city']);
            $attributes['city'] = $city === '' ? null : $city;
        }

        return $attributes;
    }

    /** @return array<string, mixed> */
    private static function rule(DeliveryFeeRule $rule): array
    {
        $zone = $rule->deliveryZone;

        return [
            'id' => $rule->public_id,
            'name' => $rule->name,
            'zone' => $zone === null ? null : ['id' => $zone->public_id, 'name' => $zone->name],
            'base_fee_centimes' => $rule->base_fee_centimes,
            'per_ring_centimes' => $rule->per_ring_centimes,
            'max_fee_centimes' => $rule->max_fee_centimes,
            'distance_bands' => $rule->distance_bands,
            'minimum_order_centimes' => $rule->minimum_order_centimes,
            'small_order_threshold_centimes' => $rule->small_order_threshold_centimes,
            'small_order_fee_centimes' => $rule->small_order_fee_centimes,
            'currency' => (string) ($rule->getAttribute('currency') ?? 'CDF'),
            'active' => $rule->active,
            'updated_at' => $rule->updated_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private static function rate(TaxRate $rate): array
    {
        return [
            'id' => $rate->public_id,
            'country_code' => $rate->country_code,
            'city' => $rate->city,
            'label' => $rate->label,
            'rate_basis_points' => $rate->rate_basis_points,
            'inclusive' => $rate->inclusive,
            'applies_to_fees' => $rate->applies_to_fees,
            'active' => $rate->active,
            'updated_at' => $rate->updated_at?->toIso8601String(),
        ];
    }
}
