<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Cities\CityDirectory;
use App\Application\Payments\PaymentService;
use App\Domain\Accounts\Permission;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\OrderCancelRequest;
use App\Models\Payment;
use App\Models\SettlementAdjustment;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Every refund in one list, as the portal redesign draws the Refunds page
 * (Dec 2026): cancels waiting for a second administrator, refunds with the
 * payment provider, refunds the provider refused (settled by hand), money
 * already back, and requests turned down. With who pays, where the money
 * goes, and the day's figures.
 */
final class RefundsController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    public const STATUSES = ['approval', 'provider', 'failed', 'refunded', 'refused'];

    private const ROWS = 100;

    public function __invoke(Request $request): JsonResponse|StreamedResponse
    {
        $this->requirePermission($request, Permission::AdminFinanceManage);
        $filters = $request->validate([
            'status' => ['nullable', 'in:all,'.implode(',', self::STATUSES)],
            'who_pays' => ['nullable', 'in:tastylife,restaurant,driver'],
            'day' => ['nullable', 'in:today,week,all'],
        ]);
        $tz = app(CityDirectory::class)->timezone(null);
        $now = CarbonImmutable::now($tz);
        $since = match ($filters['day'] ?? 'all') {
            'today' => $now->startOfDay(),
            'week' => $now->subDays(6)->startOfDay(),
            default => null,
        };
        $status = $filters['status'] ?? 'all';
        $whoPays = $filters['who_pays'] ?? null;

        $inCities = fn (): Builder => $this->inAdminCities(Order::query(), 'branch.city_id')->select('id');

        $payments = Payment::query()->whereNotNull('refund_required_at')->whereIn('order_id', $inCities())
            ->when($since !== null, fn ($q) => $q->where('refund_required_at', '>=', $since->utc()))
            ->with(['order.customer', 'order.branch.restaurant'])
            ->orderByDesc('refund_required_at')->limit(500)->get();
        $requests = OrderCancelRequest::query()->whereIn('status', ['pending', 'rejected'])->whereIn('order_id', $inCities())
            ->when($since !== null, fn ($q) => $q->where('created_at', '>=', $since->utc()))
            ->with(['order.customer', 'order.branch.restaurant', 'requester'])
            ->orderByDesc('created_at')->limit(500)->get();

        // Who pays each refunded order: a charge on a statement, else TastyLife.
        $orderIds = $payments->pluck('order_id')->merge($requests->pluck('order_id'))->unique()->values();
        $charges = SettlementAdjustment::query()->whereIn('order_id', $orderIds)->where('amount_minor', '<', 0)
            ->with(['restaurant', 'driver.fleetPartner', 'driver.user'])->get()->keyBy('order_id');

        $rows = $payments->toBase()->map(fn (Payment $p): array => $this->paymentRow($p, $charges->get($p->order_id), $now))
            ->merge($requests->toBase()->map(fn (OrderCancelRequest $r): array => $this->requestRow($r, $now)));
        if ($whoPays !== null) {
            $rows = $rows->where('who_pays', $whoPays);
        }

        $counts = ['all' => $rows->count()] + collect(self::STATUSES)->mapWithKeys(fn (string $s): array => [$s => $rows->where('status', $s)->count()])->all();
        $shown = ($status === 'all' ? $rows : $rows->where('status', $status))
            // Work waiting first, oldest first; then the rest, newest first.
            ->sortBy(fn (array $r): array => [in_array($r['status'], ['approval', 'failed'], true) ? 0 : 1, in_array($r['status'], ['approval', 'failed'], true) ? -$r['age_minutes'] : $r['age_minutes']])
            ->take(self::ROWS)->values()->all();

        if ($request->routeIs('*.refunds.download')) {
            return $this->csv($request, ($status === 'all' ? $rows : $rows->where('status', $status))->values()->all());
        }

        return ApiResponse::data([
            'summary' => $this->summary($request, $inCities, $now),
            'counts' => $counts,
            'rows' => $shown,
        ]);
    }

    /**
     * The same list as a spreadsheet, audited.
     *
     * @param  list<array<string, mixed>>  $rows
     */
    private function csv(Request $request, array $rows): StreamedResponse
    {
        app(AuditLogger::class)->record('refunds.downloaded', actor: $request->user(), after: ['rows' => count($rows)]);

        return response()->streamDownload(function () use ($rows): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['order', 'customer', 'reason', 'who_pays', 'paid_by', 'amount', 'currency', 'sent_to', 'status', 'age_minutes'], escape: '');
            foreach ($rows as $r) {
                $line = [$r['order_reference'], $r['customer'], $r['reason'] ?? $r['reason_code'], $r['who_pays'], $r['payer_name'],
                    number_format($r['amount_minor'] / 100, 2, '.', ''), $r['currency'], $r['sent_to'], $r['status'], $r['age_minutes']];
                // A value starting with = + - @ is not run as a formula by a spreadsheet.
                fputcsv($out, array_map(fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) === 1 ? "'".$v : $v, $line), escape: '');
            }
            fclose($out);
        }, 'refunds.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** @return array<string, mixed> */
    private function paymentRow(Payment $p, ?SettlementAdjustment $charge, CarbonImmutable $now): array
    {
        $failed = $p->refunded_at === null && $p->refund_requested_at === null
            && $p->refund_failure_reason !== null && $p->refund_failure_reason !== PaymentService::REFUND_RETRYING;
        $order = $p->order;

        return [
            'kind' => 'payment',
            'id' => (string) $p->public_id,
            'order_id' => $order?->public_id,
            'order_reference' => $order?->reference,
            'customer' => $order?->customer?->name,
            'reason_code' => $order?->getAttribute('cancellation_code'),
            'reason' => $order?->getAttribute('cancellation_reason'),
            'who_pays' => $charge === null ? 'tastylife' : (string) $charge->party_type,
            'payer_name' => $charge === null ? null : ($charge->party_type === 'restaurant'
                ? $charge->restaurant?->name
                : ($charge->driver?->fleetPartner?->name ?? $charge->driver?->user?->name)),
            'amount_minor' => (int) $p->amount_centimes,
            'currency' => (string) $p->currency,
            'sent_to' => (string) $p->provider,
            'status' => $p->refunded_at !== null ? 'refunded' : ($failed ? 'failed' : 'provider'),
            'failure_reason' => $failed ? $p->refund_failure_reason : null,
            'refunded_at' => $p->refunded_at?->toIso8601String(),
            'age_minutes' => (int) CarbonImmutable::instance($p->refund_required_at)->diffInMinutes($now, true),
            'settle_by_hand' => $failed,
            'mine' => false,
        ];
    }

    /** @return array<string, mixed> */
    private function requestRow(OrderCancelRequest $r, CarbonImmutable $now): array
    {
        $order = $r->order;

        return [
            'kind' => 'request',
            'id' => (string) $r->public_id,
            'order_id' => $order?->public_id,
            'order_reference' => $order?->reference,
            'customer' => $order?->customer?->name,
            'reason_code' => $r->getAttribute('reason_code'),
            'reason' => $r->getAttribute('note'),
            'who_pays' => (string) $r->getAttribute('who_pays'),
            'payer_name' => $r->getAttribute('who_pays') === 'restaurant' ? $order?->branch?->restaurant?->name : null,
            'amount_minor' => (int) $r->getAttribute('amount_minor'),
            'currency' => (string) $r->getAttribute('currency'),
            'sent_to' => $order?->getRawOriginal('payment_method'),
            'status' => $r->status === 'pending' ? 'approval' : 'refused',
            'failure_reason' => $r->status === 'rejected' ? $r->getAttribute('decision_note') : null,
            'refunded_at' => null,
            'age_minutes' => (int) CarbonImmutable::instance($r->created_at)->diffInMinutes($now, true),
            'settle_by_hand' => false,
            'requested_by' => $r->requester?->name,
            'mine' => (int) $r->getAttribute('requested_by') === (int) request()->user()?->getKey(),
        ];
    }

    /**
     * The day's figures: waiting for approval, refunded today, the share
     * restaurants paid, refunds the provider refused, and where today's
     * refunds stand.
     *
     * @param  callable(): Builder<Order>  $inCities
     * @return array<string, mixed>
     */
    private function summary(Request $request, callable $inCities, CarbonImmutable $now): array
    {
        $today = $now->startOfDay()->utc();
        $waiting = OrderCancelRequest::query()->where('status', 'pending')->whereIn('order_id', $inCities())->get(['created_at', 'requested_by']);
        $refundedToday = Payment::query()->whereIn('order_id', $inCities())->where('refunded_at', '>=', $today)->get(['order_id', 'amount_centimes']);
        $chargedToday = SettlementAdjustment::query()->whereIn('order_id', $refundedToday->pluck('order_id'))->where('party_type', 'restaurant')->where('amount_minor', '<', 0)->distinct()->count('order_id');
        $failed = Payment::query()->whereIn('order_id', $inCities())->whereNotNull('refund_required_at')->whereNull('refunded_at')->whereNull('refund_requested_at')
            ->whereNotNull('refund_failure_reason')->where('refund_failure_reason', '!=', PaymentService::REFUND_RETRYING)->count();
        $askedToday = Payment::query()->whereIn('order_id', $inCities())->where('refund_required_at', '>=', $today)->get(['refunded_at', 'refund_requested_at', 'refund_failure_reason']);
        $oldest = $waiting->min('created_at');

        // The day hour by hour, for the small lines on the figures.
        $hours = range(0, $now->hour);
        $hourOf = fn ($at): int => (int) CarbonImmutable::instance($at)->setTimezone($now->getTimezone())->hour;
        $requestsToday = OrderCancelRequest::query()->whereIn('order_id', $inCities())->where('created_at', '>=', $today)->get(['created_at']);
        $refundedFull = Payment::query()->whereIn('order_id', $inCities())->where('refunded_at', '>=', $today)->get(['refunded_at', 'amount_centimes']);
        $failedToday = Payment::query()->whereIn('order_id', $inCities())->where('updated_at', '>=', $today)->whereNotNull('refund_failure_reason')
            ->where('refund_failure_reason', '!=', PaymentService::REFUND_RETRYING)->whereNull('refunded_at')->get(['updated_at']);
        $series = [
            'asked' => array_map(fn (int $h): int => $requestsToday->filter(fn ($r) => $hourOf($r->created_at) === $h)->count(), $hours),
            'refunded_minor' => array_map(fn (int $h): int => (int) $refundedFull->filter(fn ($p) => $hourOf($p->refunded_at) === $h)->sum('amount_centimes'), $hours),
            'failed' => array_map(fn (int $h): int => $failedToday->filter(fn ($p) => $hourOf($p->updated_at) === $h)->count(), $hours),
        ];

        return [
            'waiting' => [
                'count' => $waiting->count(),
                // Requests this administrator asked for are someone else's to approve.
                'yours' => $waiting->where('requested_by', '!=', $request->user()->getKey())->count(),
                'oldest_minutes' => $oldest === null ? null : (int) CarbonImmutable::instance($oldest)->diffInMinutes($now, true),
            ],
            'refunded_today' => ['count' => $refundedToday->count(), 'amount_minor' => (int) $refundedToday->sum('amount_centimes')],
            'restaurant_share_percent' => $refundedToday->count() === 0 ? null : (int) round(100 * $chargedToday / $refundedToday->count()),
            'failed' => $failed,
            'by_hour' => $series,
            'pipeline' => [
                'asked' => $askedToday->count() + $waiting->count(),
                'approval' => $waiting->count(),
                'provider' => $askedToday->filter(fn ($p) => $p->refunded_at === null && ($p->refund_failure_reason === null || $p->refund_failure_reason === PaymentService::REFUND_RETRYING))->count(),
                'failed' => $failed,
                'refunded' => $refundedToday->count(),
            ],
        ];
    }
}
