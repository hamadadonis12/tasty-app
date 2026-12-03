<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Customers\CatalogueCache;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\DeliveryFeeRule;
use App\Models\DeliveryZone;
use App\Models\TaxRate;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
