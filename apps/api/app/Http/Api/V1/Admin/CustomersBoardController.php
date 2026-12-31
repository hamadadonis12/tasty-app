<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Customers\CustomerDirectory;
use App\Domain\Accounts\Permission;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Support\Security\ContactMask;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Customers as the portal redesign draws them (Dec 2026): how many in each
 * group (all, ordered this week, VIP, watch list, blocked), a list with
 * orders, money spent and a tag, and one customer opened beside it.
 *
 * Rows are given for a search or for the short groups (VIP, watch list,
 * blocked); never the whole customer base page by page (review of PR #51).
 * Phone numbers are masked.
 *
 *  - VIP: VIP_ORDERS or more delivered orders.
 *  - Watch list: WATCH_REFUNDS or more refunds in the last 30 days.
 *  - Blocked: support stopped their login.
 */
final class CustomersBoardController extends Controller
{
    use RequiresPermission;

    public const VIP_ORDERS = 20;

    public const WATCH_REFUNDS = 3;

    public const VIEWS = ['all', 'week', 'vip', 'watch', 'blocked'];

    private const LISTED = ['vip', 'watch', 'blocked'];

    /** How many recent customers the board opens with. */
    private const RECENT = 20;

    public function __invoke(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminOrderView);
        $f = $request->validate([
            'view' => ['nullable', 'in:'.implode(',', self::VIEWS)],
            'q' => ['nullable', 'string', 'max:120'],
            'selected' => ['nullable', 'uuid'],
        ]);
        $view = $f['view'] ?? 'all';
        $term = trim((string) ($f['q'] ?? ''));

        $delivered = DB::table('orders')->where('status', 'delivered')->groupBy('customer_id')
            ->selectRaw('customer_id, count(*) as n, sum(total_centimes) as spent');
        $refunds = DB::table('payments')->join('orders', 'orders.id', '=', 'payments.order_id')
            ->where('payments.refund_required_at', '>=', now()->subDays(30))
            ->groupBy('orders.customer_id')->selectRaw('orders.customer_id, count(distinct orders.id) as n');
        $week = DB::table('orders')->where('placed_at', '>=', now()->subDays(7))->distinct()->select('customer_id');
        $blocked = DB::table('customers')->join('users', 'users.id', '=', 'customers.user_id')->whereNotNull('users.suspended_at')->select('customers.id');

        $counts = [
            'all' => DB::table('customers')->count(),
            'week' => DB::query()->fromSub($week, 'w')->count(),
            'vip' => DB::query()->fromSub($delivered, 'd')->where('n', '>=', self::VIP_ORDERS)->count(),
            'watch' => DB::query()->fromSub($refunds, 'r')->where('n', '>=', self::WATCH_REFUNDS)->count(),
            'blocked' => $blocked->count(),
        ];

        $searching = mb_strlen($term) >= 3;
        $rows = collect();
        if (! $searching && in_array($view, ['all', 'week'], true)) {
            // The design opens on a list: the customers who ordered last,
            // a short list only (never everyone page by page; search finds the rest).
            $recent = DB::table('orders')->groupBy('customer_id')->selectRaw('customer_id, max(placed_at) as last_at');
            $rows = Customer::query()->joinSub($recent, 'r', 'r.customer_id', '=', 'customers.id')
                ->when($view === 'week', fn ($q) => $q->where('r.last_at', '>=', now()->subDays(7)))
                ->orderByDesc('r.last_at')->limit(self::RECENT)->select('customers.*')->with('user')->get();
        } elseif ($searching || in_array($view, self::LISTED, true)) {
            $query = $searching ? app(CustomerDirectory::class)->query(['q' => $term]) : Customer::query();
            $query->when($view === 'week', fn ($q) => $q->whereIn('id', $week))
                ->when($view === 'vip', fn ($q) => $q->whereIn('id', DB::query()->fromSub($delivered, 'd')->where('n', '>=', self::VIP_ORDERS)->select('customer_id')))
                ->when($view === 'watch', fn ($q) => $q->whereIn('id', DB::query()->fromSub($refunds, 'r')->where('n', '>=', self::WATCH_REFUNDS)->select('customer_id')))
                ->when($view === 'blocked', fn ($q) => $q->whereIn('id', $blocked));
            $rows = $query->with('user')->orderByDesc('id')->limit(50)->get();
        }

        $selected = isset($f['selected']) ? Customer::query()->where('public_id', $f['selected'])->with('user')->first() : null;
        $people = $rows->when($selected !== null && ! $rows->contains('id', $selected->id), fn (Collection $c) => $c->push($selected));
        $figures = $this->figures($people->pluck('id'));

        return ApiResponse::data([
            'counts' => $counts,
            'needs_search' => false,
            'rows' => $rows->map(fn (Customer $c): array => $this->row($c, $figures))->values()->all(),
            'selected' => $selected === null ? null : $this->row($selected, $figures) + $this->detail($selected),
            'currency' => 'CDF',
        ]);
    }

    /**
     * Orders, money spent and recent refunds of these customers.
     *
     * @param  Collection<int, int>  $ids
     * @return array<string, Collection<int|string, mixed>>
     */
    private function figures(Collection $ids): array
    {
        return [
            'orders' => DB::table('orders')->whereIn('customer_id', $ids)->groupBy('customer_id')->selectRaw('customer_id, count(*) as n')->pluck('n', 'customer_id'),
            'delivered' => DB::table('orders')->whereIn('customer_id', $ids)->where('status', 'delivered')->groupBy('customer_id')
                ->selectRaw('customer_id, count(*) as n, sum(total_centimes) as spent')->get()->keyBy('customer_id'),
            'refunds' => DB::table('payments')->join('orders', 'orders.id', '=', 'payments.order_id')->whereIn('orders.customer_id', $ids)
                ->where('payments.refund_required_at', '>=', now()->subDays(30))->groupBy('orders.customer_id')
                ->selectRaw('orders.customer_id, count(distinct orders.id) as n')->pluck('n', 'customer_id'),
        ];
    }

    /**
     * @param  array<string, Collection<int|string, mixed>>  $f
     * @return array<string, mixed>
     */
    private function row(Customer $c, array $f): array
    {
        $delivered = $f['delivered']->get($c->id);
        $deliveredCount = (int) ($delivered->n ?? 0);
        $orders = (int) ($f['orders'][$c->id] ?? 0);
        $refunds = (int) ($f['refunds'][$c->id] ?? 0);
        $user = $c->getRelationValue('user');
        $tag = match (true) {
            $user !== null && $user->isDeleted() => 'deleted',
            $user !== null && $user->isSuspended() => 'blocked',
            $refunds >= self::WATCH_REFUNDS => 'watch',
            $deliveredCount >= self::VIP_ORDERS => 'vip',
            $c->created_at !== null && $c->created_at->gt(now()->subDays(30)) && $orders <= 2 => 'new',
            $deliveredCount > 0 => 'good',
            default => 'no_orders',
        };

        return [
            'id' => (string) $c->public_id,
            'name' => (string) $c->name,
            'phone' => ContactMask::phone($c->getAttribute('phone')),
            'orders' => $orders,
            'spent_minor' => (int) ($delivered->spent ?? 0),
            'refunds_30_days' => $refunds,
            'tag' => $tag,
        ];
    }

    /** @return array<string, mixed> */
    private function detail(Customer $c): array
    {
        $last = DB::table('orders')->join('branches', 'branches.id', '=', 'orders.branch_id')->join('restaurants', 'restaurants.id', '=', 'branches.restaurant_id')
            ->leftJoin('payments', 'payments.order_id', '=', 'orders.id')
            ->where('orders.customer_id', $c->id)->orderByDesc('orders.id')->limit(3)
            ->get(['orders.public_id', 'orders.reference', 'orders.status', 'restaurants.name as restaurant', 'payments.refunded_at', 'payments.amount_centimes as paid']);

        return [
            'joined_at' => $c->created_at?->toIso8601String(),
            'wallet_minor' => DB::table('wallet_accounts')->where('customer_id', $c->id)->value('balance_centimes'),
            'last_orders' => $last->map(fn ($o): array => [
                'id' => (string) $o->public_id,
                'reference' => (string) $o->reference,
                'status' => (string) $o->status,
                'restaurant' => (string) $o->restaurant,
                'refunded_minor' => $o->refunded_at === null ? null : (int) $o->paid,
            ])->values()->all(),
            'cases' => DB::table('support_cases')->where('requester_id', $c->user_id)->orderByDesc('id')->limit(2)
                ->get(['public_id', 'reference', 'message', 'status'])
                ->map(fn ($s): array => ['id' => (string) $s->public_id, 'reference' => (string) $s->reference, 'message' => (string) $s->message, 'status' => (string) $s->status])->all(),
        ];
    }
}
