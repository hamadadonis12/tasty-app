<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Growth\DiscountCodes;
use App\Application\Growth\Vouchers;
use App\Domain\Accounts\Permission;
use App\Domain\Restaurants\RestaurantStatus;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\Customer;
use App\Models\DiscountCode;
use App\Models\Restaurant;
use App\Models\VoucherBatch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Vouchers for administrators (close-out: vouchers and promotions): codes
 * with a budget, funding and eligibility, batches of single-use codes, and
 * how each did. Behind the growth permission, like discount codes; every
 * change and every download of a batch's codes is audited.
 */
final class VoucherController extends Controller
{
    use RequiresPermission;

    public function __construct(
        private readonly Vouchers $vouchers,
        private readonly AuditLogger $audit,
    ) {}

    /** Codes made one at a time, with their budget, funding and results. */
    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);

        $codes = DiscountCode::query()->whereNull('voucher_batch_id')
            ->with(['restaurant:id,public_id,name', 'city:id,public_id,name', 'customer:id,public_id,name'])
            ->orderByDesc('id')->paginate(25);

        $codes->setCollection($codes->getCollection()->map(fn (DiscountCode $c): array => $this->code($c) + [
            'performance' => $this->vouchers->performance([(int) $c->getKey()]),
        ]));

        return ApiResponse::paginated($codes);
    }

    /** One code with a budget, funding and eligibility. */
    public function store(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);
        $validated = $request->validate(self::rules() + [
            'code' => ['required', 'string', 'min:4', 'max:32', 'regex:/^[A-Za-z0-9]+$/'],
            'max_uses_total' => ['nullable', 'integer', 'min:1'],
            'max_uses_per_customer' => ['required', 'integer', 'min:1', 'max:100'],
            // What the Growth page's code form could do, now that every
            // code is made here (staging report, S21): shown to every
            // customer in the app, or given to one customer only.
            'advertised' => ['sometimes', 'boolean'],
            'customer_id' => ['nullable', 'uuid'],
        ]);

        $code = DiscountCodes::normalise($validated['code']);
        if (DiscountCode::where('code', $code)->exists()) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['code' => [__('That code is already used.')]]);
        }

        $advertised = (bool) ($validated['advertised'] ?? false);
        $customerId = null;
        if (isset($validated['customer_id'])) {
            $customerId = Customer::where('public_id', $validated['customer_id'])->value('id')
                ?? throw DomainException::of(ErrorCode::ValidationFailed, ['customer_id' => [__('No customer has that id.')]]);
            if ($advertised) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['advertised' => [__('A code given to one customer cannot be shown to every customer.')]]);
            }
        }

        $record = DiscountCode::create(Vouchers::columns($validated, ...$this->places($validated)) + [
            'code' => $code,
            'max_uses_total' => $validated['max_uses_total'] ?? null,
            'max_uses_per_customer' => (int) $validated['max_uses_per_customer'],
            'advertised' => $advertised,
            'customer_id' => $customerId,
            'active' => true,
            'created_by' => $request->user()->getKey(),
        ]);

        $this->audit->record('voucher.created', $record, $request->user(), null, null, [
            'code' => $code, 'funded_by' => $record->getAttribute('funded_by'), 'budget_minor' => $record->getAttribute('budget_minor'),
            'advertised' => $advertised, 'for_customer' => $validated['customer_id'] ?? null,
        ]);

        return ApiResponse::data($this->code($record->load(['restaurant', 'city', 'customer'])), status: 201);
    }

    public function batches(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);

        $batches = VoucherBatch::query()->orderByDesc('id')->paginate(25);
        $batches->setCollection($batches->getCollection()->map(fn (VoucherBatch $b): array => $this->batch($b)));

        return ApiResponse::paginated($batches);
    }

    /** Many single-use codes at once, all with the same rules. */
    public function storeBatch(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);
        $validated = $request->validate(self::rules() + [
            'name' => ['required', 'string', 'min:3', 'max:120'],
            'prefix' => ['required', 'string', 'min:2', 'max:8', 'regex:/^[A-Za-z0-9]+$/'],
            'quantity' => ['required', 'integer', 'min:1', 'max:'.Vouchers::MAX_BATCH],
        ]);

        $batch = $this->vouchers->makeBatch(
            trim($validated['name']),
            $validated['prefix'],
            (int) $validated['quantity'],
            Vouchers::columns($validated, ...$this->places($validated)),
            $request->user(),
        );

        return ApiResponse::data($this->batch($batch), status: 201);
    }

    /** The batch's codes as a spreadsheet file, to print or hand to a partner. */
    public function download(Request $request, string $batch): StreamedResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);
        $record = $this->findBatch($batch);

        // Whoever downloads the codes can hand them out: on the trail.
        $this->audit->record('voucher_batch.downloaded', $record, $request->user());

        return response()->streamDownload(function () use ($record): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['code', 'used', 'active'], escape: '');
            DiscountCode::query()->where('voucher_batch_id', $record->getKey())->orderBy('id')
                ->select(['id', 'code', 'uses_count', 'active'])
                ->chunkById(1000, function ($codes) use ($out): void {
                    foreach ($codes as $code) {
                        fputcsv($out, [(string) $code->getAttribute('code'), (int) $code->getAttribute('uses_count') > 0 ? 'yes' : 'no', $code->getAttribute('active') ? 'yes' : 'no'], escape: '');
                    }
                });
            fclose($out);
        }, 'vouchers-'.strtolower((string) $record->getAttribute('prefix')).'-'.$record->getAttribute('public_id').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Switch off every code of the batch nobody has used yet. */
    public function closeBatch(Request $request, string $batch): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminGrowthManage);
        $validated = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255']]);
        $record = $this->findBatch($batch);

        $closed = $this->vouchers->closeBatch($record, $request->user(), trim($validated['reason']));

        return ApiResponse::data($this->batch($record) + ['codes_switched_off' => $closed]);
    }

    /** @return array<string, list<mixed>> */
    private static function rules(): array
    {
        return [
            'kind' => ['required', Rule::in(['percent', 'fixed'])],
            'percent_bps' => ['required_if:kind,percent', 'nullable', 'integer', 'min:1', 'max:10000'],
            'amount_minor' => ['required_if:kind,fixed', 'nullable', 'integer', 'min:1', 'max:100000000'],
            'currency' => ['required', Rule::in(Currency::codes())],
            'min_subtotal_minor' => ['nullable', 'integer', 'min:0'],
            'max_discount_minor' => ['nullable', 'integer', 'min:1'],
            'starts_at' => ['required', 'date'],
            'ends_at' => ['nullable', 'date', 'after:starts_at'],
            'first_order_only' => ['sometimes', 'boolean'],
            'max_previous_orders' => ['nullable', 'integer', 'min:0', 'max:1000'],
            'lapsed_days' => ['nullable', 'integer', 'min:1', 'max:730'],
            'budget_minor' => ['nullable', 'integer', 'min:1'],
            'funded_by' => ['sometimes', Rule::in(['platform', 'restaurant', 'shared'])],
            'restaurant_share_bps' => ['required_if:funded_by,shared', 'nullable', 'integer', 'min:1', 'max:9999'],
            'restaurant_id' => ['nullable', 'uuid'],
            'city_id' => ['nullable', 'uuid'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{0: ?int, 1: ?int}
     */
    private function places(array $validated): array
    {
        $restaurant = null;
        if (isset($validated['restaurant_id'])) {
            $model = Restaurant::where('public_id', $validated['restaurant_id'])->first(['id', 'status'])
                ?? throw DomainException::of(ErrorCode::ValidationFailed, ['restaurant_id' => [__('That restaurant does not exist.')]]);
            // Only a restaurant customers can order from (staging report,
            // R14): a code for one not live yet could never be used.
            if ($model->getAttribute('status') !== RestaurantStatus::Active) {
                throw DomainException::of(ErrorCode::ValidationFailed, ['restaurant_id' => [__('That restaurant is not live, so nobody could use this code there. Choose a live restaurant.')]]);
            }
            $restaurant = (int) $model->getKey();
        }
        $city = null;
        if (isset($validated['city_id'])) {
            $city = City::where('public_id', $validated['city_id'])->value('id')
                ?? throw DomainException::of(ErrorCode::ValidationFailed, ['city_id' => [__('That city does not exist.')]]);
        }

        return [$restaurant === null ? null : (int) $restaurant, $city === null ? null : (int) $city];
    }

    private function findBatch(string $publicId): VoucherBatch
    {
        return VoucherBatch::where('public_id', $publicId)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    /** @return array<string, mixed> */
    private function batch(VoucherBatch $b): array
    {
        $codes = DiscountCode::query()->where('voucher_batch_id', $b->getKey());
        $sample = (clone $codes)->with(['restaurant:id,public_id,name', 'city:id,public_id,name'])->orderBy('id')->first();

        return [
            'id' => $b->getAttribute('public_id'),
            'name' => $b->getAttribute('name'),
            'prefix' => $b->getAttribute('prefix'),
            'quantity' => (int) $b->getAttribute('quantity'),
            'active_codes' => (clone $codes)->where('active', true)->count(),
            'created_at' => $b->getAttribute('created_at')?->toIso8601String(),
            // The rules every code shares, read from the first one.
            'rules' => $sample === null ? null : $this->code($sample),
            'performance' => $this->vouchers->performance((clone $codes)->pluck('id')->map(fn ($id): int => (int) $id)->all()),
        ];
    }

    /** @return array<string, mixed> */
    private function code(DiscountCode $c): array
    {
        $budget = $c->getAttribute('budget_minor');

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
            'max_previous_orders' => $c->getAttribute('max_previous_orders'),
            'lapsed_days' => $c->getAttribute('lapsed_days'),
            'budget_minor' => $budget,
            'spent_minor' => (int) $c->getAttribute('spent_minor'),
            'budget_left_minor' => $budget === null ? null : max(0, (int) $budget - (int) $c->getAttribute('spent_minor')),
            'funded_by' => (string) $c->getAttribute('funded_by'),
            'restaurant_share_bps' => (int) $c->getAttribute('restaurant_share_bps'),
            'restaurant' => $c->getRelationValue('restaurant')?->getAttribute('name'),
            'city' => $c->getRelationValue('city')?->getAttribute('name'),
            'active' => (bool) $c->getAttribute('active'),
            // Shown to every customer in the app (S21).
            'advertised' => (bool) $c->getAttribute('advertised'),
            /**
             * Given to this one customer only (S21).
             *
             * @var array{id: string, name: string|null}|null
             */
            'customer' => ($owner = $c->getRelationValue('customer')) === null ? null : ['id' => (string) $owner->getAttribute('public_id'), 'name' => $owner->getAttribute('name')],
        ];
    }
}
