<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Growth\DiscountCodes;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Customer;
use App\Models\DiscountCode;
use App\Models\LoyaltyTier;
use App\Models\Referral;
use App\Models\Restaurant;
use App\Support\Localized;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Discount codes, loyalty tiers and referrals (audit G-127).
 */
final class GrowthController extends Controller
{
    use RequiresPermission;

    public function codes(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);

        $codes = DiscountCode::with(['restaurant:id,public_id,name', 'city:id,public_id,name', 'customer:id,public_id,name'])->orderByDesc('id')->paginate(50);
        $codes->setCollection($codes->getCollection()->map(fn (DiscountCode $c): array => $this->code($c)));

        return ApiResponse::paginated($codes);
    }

    public function storeCode(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);
        $validated = $request->validate([
            'code' => ['required', 'string', 'min:4', 'max:32', 'regex:/^[A-Za-z0-9]+$/'],
            'kind' => ['required', Rule::in(['percent', 'fixed'])],
            'percent_bps' => ['required_if:kind,percent', 'nullable', 'integer', 'min:1', 'max:10000'],
            'amount_minor' => ['required_if:kind,fixed', 'nullable', 'integer', 'min:1', 'max:100000000'],
            'currency' => ['required', Rule::in(Currency::codes())],
            'min_subtotal_minor' => ['nullable', 'integer', 'min:0'],
            'max_discount_minor' => ['nullable', 'integer', 'min:1'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'max_uses_total' => ['nullable', 'integer', 'min:1'],
            'max_uses_per_customer' => ['required', 'integer', 'min:1', 'max:100'],
            'first_order_only' => ['sometimes', 'boolean'],
            'restaurant_id' => ['nullable', 'uuid'],
            'city_id' => ['nullable', 'uuid'],
            // Shown to every customer in the app: in "My codes" (plan A2),
            // the restaurant's offers (plan F4) and the Offers screen. Off
            // unless set.
            'advertised' => ['sometimes', 'boolean'],
            // Given to this one customer: only they may use it, and it is in
            // their "My codes" (plan A2). Never advertised.
            'customer_id' => ['nullable', 'uuid'],
        ]);
        $advertised = (bool) ($validated['advertised'] ?? false);

        $code = DiscountCodes::normalise($validated['code']);
        if (DiscountCode::where('code', $code)->exists()) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['code' => [__('That code is already used.')]]);
        }

        $customerId = null;
        if (isset($validated['customer_id'])) {
            $customerId = Customer::where('public_id', $validated['customer_id'])->value('id');
            if ($customerId === null) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['customer_id' => [__('No customer has that id.')]]);
            }
            if ($advertised) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['advertised' => [__('A code given to one customer cannot be shown to every customer.')]]);
            }
        }

        $record = DiscountCode::create([
            'code' => $code,
            'kind' => $validated['kind'],
            'percent_bps' => $validated['kind'] === 'percent' ? (int) $validated['percent_bps'] : 0,
            'amount_minor' => $validated['kind'] === 'fixed' ? (int) $validated['amount_minor'] : 0,
            'currency' => $validated['currency'],
            'min_subtotal_minor' => (int) ($validated['min_subtotal_minor'] ?? 0),
            'max_discount_minor' => $validated['max_discount_minor'] ?? null,
            'starts_at' => $validated['starts_at'],
            'ends_at' => $validated['ends_at'] ?? null,
            'max_uses_total' => $validated['max_uses_total'] ?? null,
            'max_uses_per_customer' => (int) $validated['max_uses_per_customer'],
            'first_order_only' => (bool) ($validated['first_order_only'] ?? false),
            'restaurant_id' => isset($validated['restaurant_id']) ? Restaurant::where('public_id', $validated['restaurant_id'])->value('id') : null,
            'city_id' => isset($validated['city_id']) ? City::where('public_id', $validated['city_id'])->value('id') : null,
            'advertised' => $advertised,
            'customer_id' => $customerId,
            'active' => true,
            'created_by' => $request->user()->getKey(),
        ]);
        app(AuditLogger::class)->record('discount_code.created', $record, $request->user(), null, null, [
            'code' => $code,
            'kind' => $validated['kind'],
            'advertised' => $advertised,
            'for_customer' => $validated['customer_id'] ?? null,
        ]);

        return ApiResponse::data($this->code($record->load(['restaurant', 'city', 'customer'])), status: 201);
    }

    public function updateCode(Request $request, string $code): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);
        $validated = $request->validate([
            'active' => ['sometimes', 'boolean'],
            // Shown to every customer in the app or not (plans A2, F4).
            'advertised' => ['sometimes', 'boolean'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            'max_uses_total' => ['sometimes', 'nullable', 'integer', 'min:1'],
        ]);

        $record = DiscountCode::where('public_id', $code)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        if (isset($validated['max_uses_total']) && $validated['max_uses_total'] < (int) $record->getAttribute('uses_count')) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['max_uses_total' => [__('The limit cannot be below the uses already made.')]]);
        }
        if (($validated['advertised'] ?? false) && $record->getAttribute('customer_id') !== null) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['advertised' => [__('A code given to one customer cannot be shown to every customer.')]]);
        }

        $before = $record->only(array_keys($validated));
        $record->forceFill($validated)->save();
        app(AuditLogger::class)->record('discount_code.updated', $record, $request->user(), null, $before, $validated);

        return ApiResponse::data($this->code($record->load(['restaurant', 'city', 'customer'])));
    }

    public function tiers(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);

        return ApiResponse::data(LoyaltyTier::orderBy('min_points')->get()->map(fn (LoyaltyTier $t): array => [
            'id' => $t->getAttribute('public_id'),
            'code' => $t->getAttribute('code'),
            'name_en' => $t->getAttribute('name_en'),
            'name_fr' => $t->getAttribute('name_fr'),
            ...Localized::present($t, ['name']),
            'min_points' => (int) $t->getAttribute('min_points'),
            'earn_multiplier_percent' => (int) $t->getAttribute('earn_multiplier_percent'),
        ])->values()->all());
    }

    public function updateTier(Request $request, string $tier): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);
        $validated = $request->validate([
            'name_en' => ['sometimes', 'string', 'max:60'],
            'name_fr' => ['sometimes', 'string', 'max:60'],
            ...Localized::rules(['name' => 60]),
            'min_points' => ['sometimes', 'integer', 'min:0', 'max:10000000'],
            'earn_multiplier_percent' => ['sometimes', 'integer', 'min:100', 'max:300'],
        ]);

        $record = LoyaltyTier::where('public_id', $tier)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        if (isset($validated['min_points']) && LoyaltyTier::where('min_points', $validated['min_points'])->whereKeyNot($record->getKey())->exists()) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['min_points' => [__('Another tier starts at that number of points.')]]);
        }

        $before = $record->only(array_keys($validated));
        $record->forceFill($validated)->save();
        app(AuditLogger::class)->record('loyalty_tier.updated', $record, $request->user(), null, $before, $validated);

        return ApiResponse::data(['id' => $tier] + $validated);
    }

    public function referrals(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);

        $rows = Referral::with(['referrer:id,name,phone', 'referee:id,name,phone', 'qualifyingOrder:id,reference'])->orderByDesc('id')->paginate(50);
        $rows->setCollection($rows->getCollection()->map(fn (Referral $r): array => [
            'id' => $r->getAttribute('public_id'),
            'referrer' => $r->getRelationValue('referrer')?->getAttribute('name'),
            'referee' => $r->getRelationValue('referee')?->getAttribute('name'),
            'status' => $r->getAttribute('status'),
            'void_code' => $r->getAttribute('void_code'),
            'order_reference' => $r->getRelationValue('qualifyingOrder')?->getAttribute('reference'),
            'reward_points' => (int) $r->getAttribute('reward_points'),
            'created_at' => $r->getAttribute('created_at')?->toIso8601String(),
        ]));

        return ApiResponse::paginated($rows, meta: ['limits' => config('growth.referrals'), 'summary' => $this->growthSummary()]);
    }

    /**
     * The figures above the referrals: new customers in each of the last six
     * months (this month last), how many of this month's came from an
     * invitation, and the referrals by status, all rows and not one page.
     *
     * @return array<string, mixed>
     */
    private function growthSummary(): array
    {
        $months = [];
        $start = now()->startOfMonth()->subMonths(5);
        for ($i = 0; $i < 6; $i++) {
            $from = $start->copy()->addMonths($i);
            $months[] = [
                'month' => $from->format('Y-m'),
                'new_customers' => Customer::query()->where('created_at', '>=', $from)->where('created_at', '<', $from->copy()->addMonth())->count(),
            ];
        }

        $thisMonth = now()->startOfMonth();
        $referredThisMonth = Referral::query()->where('created_at', '>=', $thisMonth)->count();
        $byStatus = Referral::query()->selectRaw('status, count(*) as total, coalesce(sum(case when status = ? then reward_points else 0 end), 0) as points', ['rewarded'])
            ->groupBy('status')->get();

        $sources = Customer::query()->where('created_at', '>=', $thisMonth)->whereNotNull('heard_from')
            ->selectRaw('heard_from, count(*) as total')->groupBy('heard_from')->orderByDesc('total')->get()
            ->map(fn ($row): array => ['source' => (string) $row->getAttribute('heard_from'), 'customers' => (int) $row->getAttribute('total')])
            ->values()->all();

        return [
            'months' => $months,
            // This month's new customers who answered "How did you hear
            // about TastyLife?", most first.
            'heard_from' => $sources,
            'new_this_month' => $months[5]['new_customers'],
            'new_last_month' => $months[4]['new_customers'],
            'referred_this_month' => $referredThisMonth,
            'referrals' => $byStatus->mapWithKeys(fn ($row): array => [(string) $row->getAttribute('status') => (int) $row->getAttribute('total')])->all(),
            'points_given' => (int) $byStatus->sum(fn ($row): int => (int) $row->getAttribute('points')),
        ];
    }

    /** @return array<string, mixed> */
    private function code(DiscountCode $c): array
    {
        return [
            'id' => $c->getAttribute('public_id'),
            'code' => $c->getAttribute('code'),
            'kind' => $c->getAttribute('kind'),
            'percent_bps' => (int) $c->getAttribute('percent_bps'),
            'amount_minor' => (int) $c->getAttribute('amount_minor'),
            'currency' => $c->getAttribute('currency'),
            'min_subtotal_minor' => (int) $c->getAttribute('min_subtotal_minor'),
            'max_discount_minor' => $c->getAttribute('max_discount_minor'),
            'starts_at' => $c->getAttribute('starts_at')?->toIso8601String(),
            'ends_at' => $c->getAttribute('ends_at')?->toIso8601String(),
            'max_uses_total' => $c->getAttribute('max_uses_total'),
            'max_uses_per_customer' => (int) $c->getAttribute('max_uses_per_customer'),
            'uses_count' => (int) $c->getAttribute('uses_count'),
            'first_order_only' => (bool) $c->getAttribute('first_order_only'),
            'restaurant' => $c->getRelationValue('restaurant')?->getAttribute('name'),
            'city' => $c->getRelationValue('city')?->getAttribute('name'),
            'active' => (bool) $c->getAttribute('active'),
            // Shown to every customer in the app: "My codes" and the
            // restaurant's offers (plans A2, F4).
            'advertised' => (bool) $c->getAttribute('advertised'),
            // Given to one customer: only they may use it (plan A2).
            'customer' => $c->getRelationValue('customer') === null ? null : [
                'id' => (string) $c->getRelationValue('customer')->getAttribute('public_id'),
                'name' => (string) $c->getRelationValue('customer')->getAttribute('name'),
            ],
        ];
    }
}
