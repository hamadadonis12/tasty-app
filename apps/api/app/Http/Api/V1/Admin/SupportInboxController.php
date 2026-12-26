<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Cities\CityDirectory;
use App\Domain\Accounts\Permission;
use App\Http\Api\V1\Concerns\LimitsToAdminCities;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\Order;
use App\Models\SupportCase;
use App\Models\SupportChat;
use App\Models\SupportChatMessage;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * One support inbox, as the portal redesign draws it (Dec 2026): live chats
 * with customers and the support cases drivers, restaurants and customers
 * open, in one list, each with its order and what is wrong with it.
 *
 * Views: open (all not solved), mine, waiting (nobody answered yet) and
 * solved today. Each item opens its own conversation (chat or case).
 */
final class SupportInboxController extends Controller
{
    use LimitsToAdminCities, RequiresPermission;

    private const LIMIT = 60;

    public function __invoke(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);
        $view = (string) ($request->validate(['view' => ['nullable', 'in:open,mine,waiting,solved']])['view'] ?? 'open');
        $me = (int) $request->user()->getKey();
        $tz = app(CityDirectory::class)->timezone(null);
        $today = CarbonImmutable::now($tz)->startOfDay()->utc();

        $chats = fn () => SupportChat::query()->when($this->adminCityIds() !== null, fn ($q) => $q->where(fn ($w) => $w
            ->whereNull('order_id')->orWhereIn('order_id', $this->inAdminCities(Order::query(), 'branch.city_id')->select('id'))));
        $cases = fn () => $this->inAdminCities(SupportCase::query(), 'city_id');

        $counts = [
            'open' => $chats()->where('status', '!=', 'closed')->count() + $cases()->where('status', '!=', 'resolved')->count(),
            'mine' => $chats()->where('status', '!=', 'closed')->where('assigned_to', $me)->count()
                + $cases()->where('status', '!=', 'resolved')->where('assigned_to', $me)->count(),
            'waiting' => $chats()->where('status', 'waiting')->count() + $cases()->where('status', 'open')->whereNull('first_response_at')->count(),
            'solved' => $chats()->where('status', 'closed')->where('closed_at', '>=', $today)->count()
                + $cases()->where('status', 'resolved')->where('resolved_at', '>=', $today)->count(),
        ];

        $chatRows = $chats()
            ->when($view === 'open', fn ($q) => $q->where('status', '!=', 'closed'))
            ->when($view === 'mine', fn ($q) => $q->where('status', '!=', 'closed')->where('assigned_to', $me))
            ->when($view === 'waiting', fn ($q) => $q->where('status', 'waiting'))
            ->when($view === 'solved', fn ($q) => $q->where('status', 'closed')->where('closed_at', '>=', $today))
            ->orderByDesc('updated_at')->limit(self::LIMIT)->get();
        $caseRows = $cases()
            ->when($view === 'open', fn ($q) => $q->where('status', '!=', 'resolved'))
            ->when($view === 'mine', fn ($q) => $q->where('status', '!=', 'resolved')->where('assigned_to', $me))
            ->when($view === 'waiting', fn ($q) => $q->where('status', 'open')->whereNull('first_response_at'))
            ->when($view === 'solved', fn ($q) => $q->where('status', 'resolved')->where('resolved_at', '>=', $today))
            ->with(['requester:id,name', 'order:id,public_id,reference'])
            ->orderByDesc('updated_at')->limit(self::LIMIT)->get();

        $names = User::query()->whereIn('id', $chatRows->pluck('user_id'))->pluck('name', 'id');
        $orders = Order::query()->whereIn('id', $chatRows->pluck('order_id')->merge($caseRows->pluck('order_id'))->filter()->unique())
            ->get(['id', 'public_id', 'reference', 'status'])->keyBy('id');
        $late = $this->lateMinutes($orders->keys()->all());
        $last = SupportChatMessage::query()->whereIn('id', SupportChatMessage::query()->selectRaw('max(id)')
            ->whereIn('support_chat_id', $chatRows->pluck('id'))->where('author', '!=', 'system')->groupBy('support_chat_id'))
            ->get()->keyBy('support_chat_id');

        $order = fn (?int $id): ?array => $id === null || ! $orders->has($id) ? null : [
            'id' => (string) $orders[$id]->public_id,
            'reference' => (string) $orders[$id]->reference,
            'late_minutes' => $late[$id] ?? null,
        ];

        $items = $chatRows->toBase()->map(fn (SupportChat $c): array => [
            'kind' => 'chat',
            'id' => (string) $c->public_id,
            'name' => $names[$c->user_id] ?? null,
            'party' => 'customer',
            'preview' => $last->has($c->id) ? mb_strimwidth((string) $last[$c->id]->body, 0, 90, '…') : null,
            'at' => ($c->last_customer_message_at ?? $c->updated_at)?->toIso8601String(),
            'status' => $c->status === 'closed' ? 'solved' : ($c->status === 'waiting' ? 'waiting' : 'open'),
            'topic' => $c->getAttribute('topic'),
            'language' => $c->getAttribute('language'),
            'mine' => (int) $c->getAttribute('assigned_to') === $me,
            'order' => $order($c->order_id === null ? null : (int) $c->order_id),
        ])->merge($caseRows->toBase()->map(fn (SupportCase $c): array => [
            'kind' => 'case',
            'id' => (string) $c->public_id,
            'name' => $c->requester?->name,
            'party' => in_array($c->source, ['driver', 'restaurant', 'customer'], true) ? (string) $c->source : 'system',
            'preview' => $c->message === null ? null : mb_strimwidth((string) $c->message, 0, 90, '…'),
            'at' => ($c->updated_at ?? $c->opened_at)?->toIso8601String(),
            'status' => $c->status === 'resolved' ? 'solved' : ($c->first_response_at === null ? 'waiting' : 'open'),
            'topic' => $c->topic_code,
            'language' => null,
            'mine' => (int) $c->getAttribute('assigned_to') === $me,
            'order' => $order($c->order_id === null ? null : (int) $c->order_id),
        ]))
            // Waiting first, then the most recent.
            ->sortBy(fn (array $i): array => [$i['status'] === 'waiting' ? 0 : 1, -strtotime((string) $i['at'])])
            ->take(self::LIMIT)->values()->all();

        return ApiResponse::data(['counts' => $counts, 'items' => $items]);
    }

    /**
     * Minutes past the end of the arrival window for orders still on their way.
     *
     * @param  list<int>  $orderIds
     * @return array<int, int>
     */
    private function lateMinutes(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        $now = now();

        return Delivery::query()->whereIn('order_id', $orderIds)->whereNotIn('stage', ['delivered', 'cancelled', 'reassigned'])
            ->whereNotNull('dropoff_eta_at')->where('dropoff_eta_at', '<', $now->copy()->subMinutes(10))
            ->get(['order_id', 'dropoff_eta_at'])
            ->mapWithKeys(fn (Delivery $d): array => [(int) $d->order_id => (int) $d->dropoff_eta_at->copy()->addMinutes(10)->diffInMinutes($now, true)])
            ->all();
    }
}
