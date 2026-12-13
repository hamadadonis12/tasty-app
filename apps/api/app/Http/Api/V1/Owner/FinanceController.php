<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Owner;

use App\Application\Disputes\Disputes;
use App\Application\Settlements\Commission;
use App\Application\Settlements\StatementCoverage;
use App\Application\Settlements\StatementDocuments;
use App\Domain\Accounts\Permission;
use App\Domain\Disputes\DisputeReason;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Resources\FinancePresenter;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\CommissionRule;
use App\Models\Dispute;
use App\Models\Order;
use App\Models\Restaurant;
use App\Models\SettlementStatement;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * A restaurant's money: its settlement statements, the commission it is on,
 * and its disputes (audit G-110, G-123). Owners only (owner.finance.view);
 * kitchen staff do not see what the restaurant is paid.
 */
final class FinanceController extends Controller
{
    use ResolvesOwnerBranch;

    public function statements(Request $request, string $restaurant): JsonResponse
    {
        $model = $this->financeRestaurant($request, $restaurant);

        $statements = SettlementStatement::where('party_type', 'restaurant')
            ->where('restaurant_id', $model->getKey())
            ->with('restaurant')
            ->orderByDesc('period_start')->orderBy('currency')
            ->paginate(25);
        $earlier = StatementCoverage::earlier($statements->getCollection());
        $statements->setCollection($statements->getCollection()->map(fn (SettlementStatement $s): array => FinancePresenter::statement($s, earlier: $earlier)));

        return ApiResponse::paginated($statements);
    }

    public function statement(Request $request, string $statement): JsonResponse
    {
        return ApiResponse::data(FinancePresenter::statement($this->ownStatement($request, $statement), withLines: true));
    }

    public function download(Request $request, string $statement, StatementDocuments $documents): Response
    {
        $validated = $request->validate(['format' => ['required', Rule::in(['pdf', 'csv'])]]);
        $model = $this->ownStatement($request, $statement);
        $name = $model->getAttribute('number').'.'.$validated['format'];

        return $validated['format'] === 'pdf'
            ? response($documents->pdf($model), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => "attachment; filename=\"{$name}\""])
            : response($documents->csv($model), 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => "attachment; filename=\"{$name}\""]);
    }

    public function commission(Request $request, string $restaurant, Commission $commission): JsonResponse
    {
        $model = $this->financeRestaurant($request, $restaurant);
        $current = $commission->ruleAt((int) $model->getKey(), now());

        return ApiResponse::data([
            'current' => $current === null ? null : FinancePresenter::rule($current),
            'history' => CommissionRule::where('restaurant_id', $model->getKey())->orderByDesc('effective_from')->limit(20)->get()
                ->map(fn (CommissionRule $r): array => FinancePresenter::rule($r))->values()->all(),
        ]);
    }

    public function disputes(Request $request, string $restaurant): JsonResponse
    {
        $model = $this->financeRestaurant($request, $restaurant);

        $disputes = Dispute::whereHas('order.branch', fn ($q) => $q->where('restaurant_id', $model->getKey()))
            ->with(['order', 'assignee'])
            ->orderByDesc('id')
            ->paginate(25);
        $disputes->setCollection($disputes->getCollection()->map(fn (Dispute $d): array => FinancePresenter::dispute($d, forRestaurant: true)));

        return ApiResponse::paginated($disputes, meta: [
            'reasons' => array_map(fn (string $c): array => ['code' => $c, 'label' => DisputeReason::from($c)->label()], DisputeReason::forParty('restaurant')),
        ]);
    }

    public function dispute(Request $request, string $dispute): JsonResponse
    {
        return ApiResponse::data(FinancePresenter::dispute($this->ownDispute($request, $dispute), withEvents: true, forRestaurant: true));
    }

    public function openDispute(Request $request, string $order, Disputes $disputes): JsonResponse
    {
        $validated = $request->validate([
            'reason_code' => ['required', Rule::in(DisputeReason::forParty('restaurant'))],
            // What happened, in words, on every report (QA D7, D11).
            'description' => ['required', 'string', 'min:'.Disputes::DESCRIPTION_MIN, 'max:2000'],
        ]);

        $model = Order::where('public_id', $order)->first();
        $restaurant = $model === null ? null : Restaurant::withTrashed()->find(Branch::withTrashed()->whereKey($model->branch_id)->value('restaurant_id'));
        if ($restaurant === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }
        $this->financeRestaurant($request, (string) $restaurant->getAttribute('public_id'));

        $dispute = $disputes->open($model, 'restaurant', $request->user(), $validated['reason_code'], (string) $validated['description']);

        return ApiResponse::data(FinancePresenter::dispute($dispute->load('order'), forRestaurant: true), status: 201);
    }

    public function comment(Request $request, string $dispute, Disputes $disputes): JsonResponse
    {
        $validated = $request->validate(['note' => ['required', 'string', 'max:2000']]);
        $model = $this->ownDispute($request, $dispute);
        $disputes->comment($model, 'restaurant', $request->user(), $validated['note']);

        return ApiResponse::data(FinancePresenter::dispute($model, withEvents: true, forRestaurant: true), status: 201);
    }

    private function financeRestaurant(Request $request, string $publicId): Restaurant
    {
        $restaurant = $this->restaurantFor($request, $publicId);

        if (! $this->user($request)->hasPermissionTo(Permission::OwnerFinanceView->value)) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        return $restaurant;
    }

    private function ownStatement(Request $request, string $publicId): SettlementStatement
    {
        $statement = SettlementStatement::where('public_id', $publicId)->where('party_type', 'restaurant')
            ->with(['restaurant', 'city'])->first();
        $restaurant = $statement?->getRelationValue('restaurant');

        if (! $restaurant instanceof Restaurant) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $this->financeRestaurant($request, (string) $restaurant->getAttribute('public_id'));

        return $statement;
    }

    private function ownDispute(Request $request, string $publicId): Dispute
    {
        $dispute = Dispute::where('public_id', $publicId)->with(['order', 'assignee'])->first();
        $order = $dispute?->getRelationValue('order');
        $restaurant = $order instanceof Order ? Restaurant::withTrashed()->find(Branch::withTrashed()->whereKey($order->branch_id)->value('restaurant_id')) : null;

        if ($dispute === null || $restaurant === null) {
            throw DomainException::of(ErrorCode::NotFound);
        }

        $this->financeRestaurant($request, (string) $restaurant->getAttribute('public_id'));

        return $dispute;
    }
}
