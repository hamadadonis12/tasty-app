<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Payments\PaymentService;
use App\Application\Settlements\CashLimitReport;
use App\Application\Settlements\Commission;
use App\Application\Settlements\DriverCashLedger;
use App\Application\Settlements\Reconciliation;
use App\Application\Settlements\SettlementGenerator;
use App\Application\Settlements\StatementCoverage;
use App\Application\Settlements\StatementDocuments;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Resources\FinancePresenter;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\City;
use App\Models\CommissionRule;
use App\Models\Driver;
use App\Models\Payment;
use App\Models\ReconciliationMismatch;
use App\Models\ReconciliationReport;
use App\Models\Restaurant;
use App\Models\SettlementAdjustment;
use App\Models\SettlementStatement;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Commission, settlement statements, adjustments and the daily
 * reconciliation (audit G-110, G-123). Records only: no money moves here.
 */
final class FinanceController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    // --- Commission -----------------------------------------------------------

    public function rules(Request $request, string $restaurant, Commission $commission): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $model = $this->restaurant($restaurant);
        $current = $commission->ruleAt((int) $model->getKey(), now());

        return ApiResponse::data([
            'restaurant' => ['id' => $model->getAttribute('public_id'), 'name' => $model->getAttribute('name'), 'currency' => $model->getAttribute('currency')],
            'current' => $current === null ? null : FinancePresenter::rule($current),
            'history' => CommissionRule::where('restaurant_id', $model->getKey())->orderByDesc('effective_from')->get()
                ->map(fn (CommissionRule $r): array => FinancePresenter::rule($r))->values()->all(),
        ]);
    }

    public function storeRule(Request $request, string $restaurant, Commission $commission): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $validated = $request->validate([
            'percent_bps' => ['required', 'integer', 'min:0', 'max:10000'],
            'fixed_minor' => ['required', 'integer', 'min:0', 'max:100000000'],
            'currency' => ['required', Rule::in(Currency::codes())],
            'effective_from' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $rule = $commission->addRule($this->restaurant($restaurant), (int) $validated['percent_bps'], (int) $validated['fixed_minor'],
            $validated['currency'], CarbonImmutable::parse($validated['effective_from']), $request->user(), $validated['note'] ?? null);

        return ApiResponse::data(FinancePresenter::rule($rule), status: 201);
    }

    // --- Statements -----------------------------------------------------------

    public function statements(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $validated = $request->validate([
            'party_type' => ['nullable', Rule::in(['restaurant', 'driver'])],
            'status' => ['nullable', Rule::in(['issued', 'paid', 'carried_forward'])],
            'city_id' => ['nullable', 'uuid'],
        ]);

        // Only the administrator's cities (tracker B1), here and in the totals.
        $statements = $this->inAdminCities(SettlementStatement::query(), 'city_id')
            ->when(isset($validated['party_type']), fn ($q) => $q->where('party_type', $validated['party_type']))
            ->when(isset($validated['status']), fn ($q) => $q->where('status', $validated['status']))
            ->when(isset($validated['city_id']), fn ($q) => $q->whereHas('city', fn ($c) => $c->where('public_id', $validated['city_id'])))
            ->with(['restaurant', 'driver.user'])
            ->orderByDesc('period_start')->orderBy('id')
            ->paginate(50);

        /*
         * Totals per currency for issued statements, never one mixed sum, and
         * never netting what TastyLife pays out against what it is owed
         * (PR #50 review 4): owed_by_currency is what TastyLife still pays,
         * receivable_by_currency what parties still owe it. Over every
         * statement, not just this page.
         */
        $totals = $this->inAdminCities(SettlementStatement::query(), 'city_id')->where('status', 'issued')
            ->when(isset($validated['party_type']), fn ($q) => $q->where('party_type', $validated['party_type']))
            ->selectRaw('currency, sum(case when net_minor > 0 then net_minor else 0 end) as payable, sum(case when net_minor < 0 then -net_minor else 0 end) as receivable')
            ->groupBy('currency')->orderBy('currency')->toBase()->get();
        $owed = $totals->filter(fn ($row): bool => (int) $row->payable > 0)
            ->map(fn ($row): array => ['currency' => $row->currency, 'net_minor' => (int) $row->payable])->values()->all();

        // A negative statement is now carried forward, not left issued: the
        // debt lives in an adjustment waiting for the party's next statement.
        // Until one takes it, it is still owed, so it is counted here; once a
        // statement takes it, that statement's net includes it instead.
        $carried = SettlementAdjustment::query()
            ->where('reason_code', SettlementGenerator::CARRIED_FORWARD)
            ->whereNull('settlement_statement_id')
            ->where('amount_minor', '<', 0)
            ->tap(fn ($q) => $this->partiesInMyCities($q))
            ->when(isset($validated['party_type']), fn ($q) => $q->where('party_type', $validated['party_type']))
            ->selectRaw('currency, sum(-amount_minor) as receivable')
            ->groupBy('currency')->toBase()->get()
            ->mapWithKeys(fn ($row): array => [(string) $row->currency => (int) $row->receivable]);
        $receivableByCurrency = $totals->mapWithKeys(fn ($row): array => [(string) $row->currency => (int) $row->receivable]);
        foreach ($carried as $currency => $amount) {
            $receivableByCurrency[$currency] = ($receivableByCurrency[$currency] ?? 0) + $amount;
        }
        $receivable = $receivableByCurrency->filter(fn (int $amount): bool => $amount > 0)->sortKeys()
            ->map(fn (int $amount, string $currency): array => ['currency' => $currency, 'net_minor' => $amount])->values()->all();

        $earlier = StatementCoverage::earlier($statements->getCollection());
        $statements->setCollection($statements->getCollection()->map(fn (SettlementStatement $s): array => FinancePresenter::statement($s, earlier: $earlier)));

        return ApiResponse::paginated($statements, meta: ['owed_by_currency' => $owed, 'receivable_by_currency' => $receivable]);
    }

    public function statement(Request $request, string $statement): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);

        return ApiResponse::data(FinancePresenter::statement($this->statementFor($statement), withLines: true));
    }

    public function download(Request $request, string $statement, StatementDocuments $documents): Response
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $validated = $request->validate(['format' => ['required', Rule::in(['pdf', 'csv'])]]);
        $model = $this->statementFor($statement);
        $name = $model->getAttribute('number').'.'.$validated['format'];

        return $validated['format'] === 'pdf'
            ? response($documents->pdf($model), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"{$name}\""])
            : response($documents->csv($model), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"{$name}\""]);
    }

    public function markPaid(Request $request, string $statement, SettlementGenerator $generator): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $validated = $request->validate([
            'payment_reference' => ['required', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $paid = $generator->markPaid($this->statementFor($statement), $request->user(), $validated['payment_reference'], $validated['note'] ?? null);

        return ApiResponse::data(FinancePresenter::statement($paid->load(['restaurant', 'driver.user'])));
    }

    /**
     * Generate statements now, for a finished period (the weekly job does
     * this on its own; this is for a catch-up or a different period).
     */
    public function generate(Request $request, SettlementGenerator $generator): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $validated = $request->validate([
            'city_id' => ['required', 'uuid'],
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after:from'],
        ]);

        $city = $this->city($validated['city_id']);
        $tz = (string) $city->getAttribute('timezone');
        $made = $generator->generate($city,
            CarbonImmutable::parse($validated['from'], $tz)->startOfDay()->utc(),
            CarbonImmutable::parse($validated['to'], $tz)->startOfDay()->utc());

        app(AuditLogger::class)->record('settlement.generated', $city, $request->user(), null, null, $made + ['from' => $validated['from'], 'to' => $validated['to']]);

        return ApiResponse::data($made, status: 201);
    }

    // --- Adjustments ----------------------------------------------------------

    public function adjustments(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);

        $rows = $this->partiesInMyCities(SettlementAdjustment::query())->with(['restaurant:id,public_id,name', 'driver.user:id,name', 'creator:id,name', 'statement:id,public_id,number'])
            ->orderByDesc('id')->paginate(50);
        $rows->setCollection($rows->getCollection()->map(fn (SettlementAdjustment $a): array => [
            'id' => $a->getAttribute('public_id'),
            'party_type' => $a->getAttribute('party_type'),
            'party_name' => $a->getAttribute('party_type') === 'restaurant'
                ? $a->getRelationValue('restaurant')?->getAttribute('name')
                : $a->getRelationValue('driver')?->getRelationValue('user')?->getAttribute('name'),
            'amount_minor' => (int) $a->getAttribute('amount_minor'),
            'currency' => $a->getAttribute('currency'),
            'reason_code' => $a->getAttribute('reason_code'),
            'note' => $a->getAttribute('note'),
            'statement_number' => $a->getRelationValue('statement')?->getAttribute('number'),
            'created_by' => $a->getRelationValue('creator')?->getAttribute('name'),
            'created_at' => $a->getAttribute('created_at')?->toIso8601String(),
        ]));

        return ApiResponse::paginated($rows);
    }

    public function storeAdjustment(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $validated = $request->validate([
            'party_type' => ['required', Rule::in(['restaurant', 'driver'])],
            'party_id' => ['required', 'uuid'],
            'amount_minor' => ['required', 'integer', 'not_in:0', 'between:-100000000,100000000'],
            'currency' => ['required', Rule::in(Currency::codes())],
            'reason_code' => ['required', Rule::in(['correction', 'bonus', 'penalty', 'equipment', 'other'])],
            'note' => ['required', 'string', 'max:500'],
        ]);

        $party = $validated['party_type'] === 'restaurant'
            ? $this->inAdminCities(Restaurant::query(), 'city_id')->where('public_id', $validated['party_id'])->first()
            : $this->inAdminCities(Driver::query(), 'city_id')->where('public_id', $validated['party_id'])->first();
        if ($party === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $adjustment = SettlementAdjustment::create([
            'party_type' => $validated['party_type'],
            'restaurant_id' => $party instanceof Restaurant ? $party->getKey() : null,
            'driver_id' => $party instanceof Driver ? $party->getKey() : null,
            'currency' => $validated['currency'],
            'amount_minor' => (int) $validated['amount_minor'],
            'reason_code' => $validated['reason_code'],
            'note' => $validated['note'],
            'created_by' => $request->user()->getKey(),
        ]);
        app(AuditLogger::class)->record('settlement.adjustment_added', $adjustment, $request->user(), $validated['note'], null, $validated);

        return ApiResponse::data(['id' => $adjustment->getAttribute('public_id')], status: 201);
    }

    // --- Payments owed back (review F11) ---------------------------------------

    /**
     * Payments whose money has to go back, for operations: `late_success`
     * (the provider confirmed after the order expired or was cancelled; a
     * refund is asked of the provider automatically), `refund_due` (flagged
     * and not refunded yet, whatever the cause) or `refund_failed` (the
     * provider refused or could not be asked; settle by hand).
     */
    public function payments(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $validated = $request->validate([
            'filter' => ['nullable', Rule::in(['late_success', 'refund_due', 'refund_failed'])],
        ]);

        $rows = $this->inAdminCities(Payment::query(), 'order.branch.city_id')
            ->with('order:id,public_id,reference')
            ->when(($validated['filter'] ?? 'refund_due') === 'late_success', fn ($q) => $q->whereNotNull('late_succeeded_at'))
            ->when(($validated['filter'] ?? 'refund_due') === 'refund_due', fn ($q) => $q->whereNotNull('refund_required_at')->whereNull('refunded_at'))
            // Not while the automatic refund is still being tried again: paid
            // back by hand then, the next try would pay it a second time.
            ->when(($validated['filter'] ?? 'refund_due') === 'refund_failed', fn ($q) => $q->whereNotNull('refund_required_at')->whereNull('refunded_at')
                ->whereNotNull('refund_failure_reason')->where('refund_failure_reason', '!=', PaymentService::REFUND_RETRYING))
            ->orderByDesc('id')
            ->paginate(50);

        $rows->setCollection($rows->getCollection()->map(fn (Payment $p): array => [
            'id' => (string) $p->getAttribute('public_id'),
            'order_id' => $p->getRelationValue('order')?->getAttribute('public_id'),
            'order_reference' => $p->getRelationValue('order')?->getAttribute('reference'),
            'provider' => (string) $p->getAttribute('provider'),
            'status' => $p->status->value,
            'amount_minor' => (int) $p->getAttribute('amount_centimes'),
            'currency' => (string) $p->getAttribute('currency'),
            'late_succeeded_at' => $p->late_succeeded_at?->toIso8601String(),
            'refund_required_at' => $p->refund_required_at?->toIso8601String(),
            'refund_requested_at' => $p->refund_requested_at?->toIso8601String(),
            'refund_failure_reason' => $p->getAttribute('refund_failure_reason'),
            'refunded_at' => $p->refunded_at?->toIso8601String(),
        ]));

        return ApiResponse::paginated($rows);
    }

    /**
     * The customer was paid back outside TastyLife (from the provider's
     * dashboard): recorded so no automatic refund pays them again (NF-151).
     */
    public function refundedByHand(Request $request, string $payment, PaymentService $payments): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $validated = $request->validate([
            'reference' => ['required', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $model = $this->inAdminCities(Payment::query(), 'order.branch.city_id')->where('public_id', $payment)->first() ?? throw DomainException::of(ErrorCode::NotFound);
        $settled = $payments->refundedByHand($model, $request->user(), $validated['reference'], $validated['note'] ?? null);

        return ApiResponse::data([
            'id' => (string) $settled->getAttribute('public_id'),
            'status' => $settled->status->value,
            'refund_reference' => $settled->getAttribute('refund_reference'),
            'refunded_at' => $settled->refunded_at?->toIso8601String(),
        ]);
    }

    // --- Drivers' cash (review F4) --------------------------------------------

    /** What a driver holds in cash for TastyLife, and its history. */
    public function driverCash(Request $request, string $driver, DriverCashLedger $ledger): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $model = $this->driverByPublicId($driver);

        return ApiResponse::data($this->cashSummary($model, $ledger));
    }

    /**
     * An administrator received cash from a driver. On the record (audit
     * log) and never more than the driver holds.
     */
    public function storeCashHandIn(Request $request, string $driver, DriverCashLedger $ledger): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $validated = $request->validate([
            'amount_minor' => ['required', 'integer', 'min:1', 'max:100000000'],
            'currency' => ['required', Rule::in(Currency::codes())],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $model = $this->driverByPublicId($driver);

        $ledger->handIn((int) $model->getKey(), (int) $validated['amount_minor'], (string) $validated['currency'], $request->user(), $validated['note'] ?? null);

        return ApiResponse::data($this->cashSummary($model, $ledger), status: 201);
    }

    /**
     * Drivers over their city's cash limit (no cash orders until they hand
     * cash in) or above the warning amount (enterprise gaps B2).
     */
    public function cashOverLimit(Request $request, CashLimitReport $report): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);

        return ApiResponse::data($report->driversToCallIn());
    }

    /**
     * The cash some drivers hold now, by currency: collected at the door and
     * not yet handed in (the drivers list's "Cash held" column). `drivers`
     * is a list of driver ids, at most 100; drivers holding nothing are left
     * out.
     */
    public function cashHeld(Request $request, CashLimitReport $report): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $validated = $request->validate([
            'drivers' => ['required', 'array', 'max:100'],
            'drivers.*' => ['uuid'],
        ]);

        return ApiResponse::data($report->heldBy(array_values($validated['drivers'])));
    }

    /**
     * Adjustments for restaurants and drivers in the administrator's cities
     * (tracker B1). An adjustment has no city of its own; its party does.
     *
     * @param  Builder<SettlementAdjustment>  $query
     * @return Builder<SettlementAdjustment>
     */
    private function partiesInMyCities(Builder $query): Builder
    {
        $cities = $this->adminCityIds();
        if ($cities === null) {
            return $query;
        }

        return $query->where(fn ($p) => $p
            ->where(fn ($r) => $r->where('party_type', 'restaurant')->whereIn('party_id', Restaurant::query()->whereIn('city_id', $cities)->select('id')))
            ->orWhere(fn ($d) => $d->where('party_type', 'driver')->whereIn('party_id', Driver::query()->whereIn('city_id', $cities)->select('id'))));
    }

    private function driverByPublicId(string $publicId): Driver
    {
        return $this->inAdminCities(Driver::query(), 'city_id')->where('public_id', $publicId)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    /** @return array{driver_id: string, held: list<array{currency: string, held_minor: int}>, entries: list<array<string, mixed>>} */
    private function cashSummary(Driver $driver, DriverCashLedger $ledger): array
    {
        $held = [];
        foreach ($ledger->heldBy((int) $driver->getKey()) as $currency => $minor) {
            $held[] = ['currency' => (string) $currency, 'held_minor' => $minor];
        }

        return [
            'driver_id' => (string) $driver->getAttribute('public_id'),
            'held' => $held,
            'entries' => $ledger->entriesFor((int) $driver->getKey()),
        ];
    }

    // --- Reconciliation -------------------------------------------------------

    public function reconciliations(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);

        $reports = $this->inAdminCities(ReconciliationReport::query(), 'city_id')->with('city:id,public_id,name')->orderByDesc('business_date')->orderBy('city_id')->paginate(30);
        $reports->setCollection($reports->getCollection()->map(fn (ReconciliationReport $r): array => $this->report($r)));

        return ApiResponse::paginated($reports);
    }

    public function reconciliation(Request $request, string $report): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $model = $this->inAdminCities(ReconciliationReport::query(), 'city_id')->where('public_id', $report)->with('city')->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));

        return ApiResponse::data($this->report($model) + [
            'mismatches' => ReconciliationMismatch::where('reconciliation_report_id', $model->getKey())
                ->with('order:id,public_id,reference,restaurant_name')->orderBy('id')->get()
                ->map(fn (ReconciliationMismatch $m): array => [
                    'code' => $m->getAttribute('code'),
                    'order_id' => $m->getRelationValue('order')?->getAttribute('public_id'),
                    'order_reference' => $m->getRelationValue('order')?->getAttribute('reference'),
                    'restaurant' => $m->getRelationValue('order')?->getAttribute('restaurant_name'),
                    'currency' => $m->getAttribute('currency'),
                    'expected_minor' => $m->getAttribute('expected_minor'),
                    'actual_minor' => $m->getAttribute('actual_minor'),
                ])->values()->all(),
        ]);
    }

    public function runReconciliation(Request $request, Reconciliation $reconciliation): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $validated = $request->validate(['city_id' => ['required', 'uuid'], 'date' => ['required', 'date', 'before_or_equal:today']]);

        $city = $this->city($validated['city_id']);
        $report = $reconciliation->run($city, CarbonImmutable::parse($validated['date'], (string) $city->getAttribute('timezone')));

        return ApiResponse::data($this->report($report->load('city')), status: 201);
    }

    /** @return array<string, mixed> */
    private function report(ReconciliationReport $r): array
    {
        return [
            'id' => $r->getAttribute('public_id'),
            'city' => $r->getRelationValue('city')?->getAttribute('name'),
            'business_date' => $r->getAttribute('business_date')?->format('Y-m-d'),
            'totals' => $r->getAttribute('totals'),
            'orders_checked' => (int) $r->getAttribute('orders_checked'),
            'mismatch_count' => (int) $r->getAttribute('mismatch_count'),
            'generated_at' => $r->getAttribute('generated_at')?->toIso8601String(),
        ];
    }

    private function statementFor(string $publicId): SettlementStatement
    {
        return $this->inAdminCities(SettlementStatement::query(), 'city_id')->where('public_id', $publicId)->with(['restaurant', 'driver.user', 'city'])
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    private function restaurant(string $publicId): Restaurant
    {
        return $this->inAdminCities(Restaurant::query(), 'city_id')->where('public_id', $publicId)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    private function city(string $publicId): City
    {
        return $this->inAdminCities(City::query(), 'id')->where('public_id', $publicId)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }
}
