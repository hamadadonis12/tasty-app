<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Admin;

use App\Application\Audit\AuditLogger;
use App\Application\Cities\AdminCityScope;
use App\Application\Support\ChatCustomerDirectory;
use App\Application\Support\SupportChats;
use App\Domain\Accounts\Permission;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Concerns\RequiresPermission;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\SupportCannedReply;
use App\Models\SupportChat;
use App\Models\SupportChatMessage;
use App\Models\User;
use App\Support\Localized;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Live support chat, for support agents (close-out): the queue, one chat
 * with its customer and their orders, taking and assigning, answering (with
 * ready answers), closing with an outcome, and the ready answers themselves.
 *
 * Giving credit uses the goodwill endpoint (its own limits) and giving a
 * payment back the support refund endpoint (POST /admin/orders/{order}/
 * support-refund); the console then closes the chat with that outcome.
 */
final class SupportChatController extends Controller
{
    use RequiresPermission;

    public function __construct(
        private readonly SupportChats $chats,
        private readonly ChatCustomerDirectory $customers,
        private readonly AuditLogger $audit,
    ) {}

    /** The queue: waiting first (longest wait at the top), then active, then recently closed. */
    public function index(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);
        $validated = $request->validate([
            'status' => ['nullable', Rule::in(['open', 'waiting', 'active', 'closed'])],
            'mine' => ['nullable', 'boolean'],
        ]);

        $status = $validated['status'] ?? 'open';
        $chats = $this->chatsInMyCities()
            ->when($status === 'open', fn ($q) => $q->where('status', '!=', 'closed'))
            ->when($status !== 'open', fn ($q) => $q->where('status', $status))
            ->when($request->boolean('mine'), fn ($q) => $q->where('assigned_to', $request->user()->id))
            ->orderByRaw("case status when 'waiting' then 0 when 'active' then 1 else 2 end")
            ->orderByRaw('coalesce(customer_waiting_since, closed_at, created_at) asc')
            ->paginate(50);

        $rows = $chats->getCollection();
        $names = $this->customers->names($rows->pluck('user_id')->map(fn ($id): int => (int) $id)->unique()->values()->all());
        $agents = User::query()->whereIn('id', $rows->pluck('assigned_to')->filter()->unique()->values())->pluck('name', 'id')->all();
        $orders = $this->customers->orderReferences($rows->pluck('order_id')->filter()->map(fn ($id): int => (int) $id)->unique()->values()->all());
        $last = SupportChatMessage::query()->whereIn('id', SupportChatMessage::query()->selectRaw('max(id)')->whereIn('support_chat_id', $rows->pluck('id'))->where('author', '!=', 'system')->groupBy('support_chat_id'))
            ->get()->keyBy('support_chat_id');

        $chats->setCollection($rows->map(fn (SupportChat $c): array => $this->summary($c, $names, $agents, $orders) + [
            'last_message' => $last->has($c->id) ? [
                'author' => $last[$c->id]->getAttribute('author'),
                'body' => mb_strimwidth((string) $last[$c->id]->getAttribute('body'), 0, 140, '…'),
                'at' => $last[$c->id]->getAttribute('created_at')?->toIso8601String(),
            ] : null,
        ]));

        return ApiResponse::paginated($chats, meta: [
            'waiting' => $this->chatsInMyCities()->where('status', 'waiting')->count(),
            'first_response_minutes' => (int) config('support.chat.first_response_minutes'),
            'reply_minutes' => (int) config('support.chat.reply_minutes'),
        ]);
    }

    public function show(Request $request, string $chat): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);
        $model = $this->find($chat);

        $userId = (int) $model->getAttribute('user_id');
        $names = $this->customers->names([$userId]);
        $agents = User::query()->whereIn('id', array_filter([$model->getAttribute('assigned_to')]))->pluck('name', 'id')->all();
        $orders = $this->customers->orderReferences($model->getAttribute('order_id') === null ? [] : [(int) $model->getAttribute('order_id')]);
        $authors = User::query()->whereIn('id', $model->messages->where('author', 'agent')->pluck('author_user_id')->unique()->values())->pluck('name', 'id');

        return ApiResponse::data($this->summary($model, $names, $agents, $orders) + [
            'outcome_note' => $model->getAttribute('outcome_note'),
            'messages' => $model->messages->map(fn (SupportChatMessage $m): array => [
                'id' => $m->public_id,
                'author' => $m->getAttribute('author'),
                'author_name' => $m->getAttribute('author') === 'agent' ? ($authors[$m->getAttribute('author_user_id')] ?? null) : null,
                'body' => $m->getAttribute('body'),
                'at' => $m->getAttribute('created_at')?->toIso8601String(),
            ])->values()->all(),
            'customer' => $this->customers->profile($userId),
            /**
             * Whether a reply also reaches the customer's phone as a
             * notification (staging report, S19). False: they see it only
             * when they open the app.
             */
            'customer_gets_push' => $this->customers->canReceivePush($userId),
            'outcomes' => SupportChats::OUTCOMES,
        ]);
    }

    /** Take the chat, or give it to a colleague who handles support. */
    /** Support writes first to a customer (customers page: "Chat"). */
    public function start(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);
        $validated = $request->validate([
            'customer_id' => ['required', 'uuid'],
            'body' => ['required', 'string', 'min:2', 'max:2000'],
        ]);
        $login = app(ChatCustomerDirectory::class)->loginOf((string) $validated['customer_id'])
            ?? throw DomainException::of(ErrorCode::ValidationFailed, ['customer_id' => [__('This customer has no account to write to.')]]);
        $user = User::query()->findOrFail($login);
        $chat = $this->chats->agentStarts($user, $request->user(), (string) $validated['body']);

        return ApiResponse::data(['id' => (string) $chat->public_id, 'reference' => (string) $chat->reference], status: 201);
    }

    public function assign(Request $request, string $chat): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);
        $validated = $request->validate(['assignee_id' => ['nullable', 'integer']]);

        $assignee = isset($validated['assignee_id'])
            ? User::query()->find($validated['assignee_id']) ?? throw DomainException::of(ErrorCode::NotFound)
            : $request->user();

        $this->chats->assign($this->find($chat), $assignee, $request->user());

        return $this->show($request, $chat);
    }

    public function reply(Request $request, string $chat): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
            'canned_reply_id' => ['nullable', 'uuid'],
        ]);

        $canned = isset($validated['canned_reply_id'])
            ? SupportCannedReply::query()->where('public_id', $validated['canned_reply_id'])->first()
            : null;

        $this->chats->agentReplies($this->find($chat), $request->user(), $validated['body'], $canned);

        return $this->show($request, $chat);
    }

    public function close(Request $request, string $chat): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);
        $validated = $request->validate([
            'outcome' => ['required', Rule::in(SupportChats::OUTCOMES)],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $this->chats->close($this->find($chat), $request->user(), $validated['outcome'], $validated['note'] ?? null);

        return $this->show($request, $chat);
    }

    public function cannedReplies(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);

        return ApiResponse::data(SupportCannedReply::query()->orderByDesc('active')->orderBy('title')->get()
            ->map(fn (SupportCannedReply $r): array => $this->canned($r))->values()->all());
    }

    public function storeCannedReply(Request $request): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);
        $validated = $request->validate([
            'title' => ['required', 'string', 'min:2', 'max:80'],
            'body_en' => ['required', 'string', 'max:2000'],
            'body_fr' => ['required', 'string', 'max:2000'],
            ...Localized::rules(['body' => 2000]),
        ]);

        $reply = SupportCannedReply::create($validated + ['active' => true, 'created_by' => $request->user()->id]);
        $this->audit->record('support_canned_reply.created', $reply, $request->user());

        return ApiResponse::data($this->canned($reply), status: 201);
    }

    public function updateCannedReply(Request $request, string $reply): JsonResponse
    {
        $this->requirePermission($request, Permission::AdminSupportManage);
        $validated = $request->validate([
            'title' => ['sometimes', 'string', 'min:2', 'max:80'],
            'body_en' => ['sometimes', 'string', 'max:2000'],
            'body_fr' => ['sometimes', 'string', 'max:2000'],
            ...Localized::rules(['body' => 2000]),
            'active' => ['sometimes', 'boolean'],
        ]);

        $model = SupportCannedReply::query()->where('public_id', $reply)->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
        $before = $model->only(array_keys($validated));
        $model->forceFill($validated)->save();
        $this->audit->record('support_canned_reply.updated', $model, $request->user(), null, $before, $validated);

        return ApiResponse::data($this->canned($model));
    }

    /**
     * @param  array<int, string>  $names
     * @param  array<int|string, string>  $agents
     * @param  array<int, array{public_id: string, reference: string}>  $orders
     * @return array<string, mixed>
     */
    private function summary(SupportChat $c, array $names, array $agents, array $orders): array
    {
        $orderId = $c->getAttribute('order_id');
        $assigned = $c->getAttribute('assigned_to');

        return [
            'id' => $c->public_id,
            'reference' => $c->reference,
            'status' => $c->getAttribute('status'),
            'topic' => $c->getAttribute('topic'),
            'language' => $c->getAttribute('language'),
            'customer_name' => $names[(int) $c->getAttribute('user_id')] ?? null,
            'order' => $orderId !== null && isset($orders[(int) $orderId]) ? [
                'id' => $orders[(int) $orderId]['public_id'],
                'reference' => $orders[(int) $orderId]['reference'],
            ] : null,
            'assigned_to' => $assigned === null ? null : ['id' => (int) $assigned, 'name' => $agents[$assigned] ?? null],
            'assigned_to_me' => $assigned !== null && (int) $assigned === (int) request()->user()?->id,
            'outcome' => $c->getAttribute('outcome'),
            'opened_at' => $c->getAttribute('created_at')?->toIso8601String(),
            'closed_at' => $c->closed_at?->toIso8601String(),
            'timers' => SupportChats::timers($c),
        ];
    }

    /** @return array<string, mixed> */
    private function canned(SupportCannedReply $r): array
    {
        return [
            'id' => $r->public_id,
            'title' => $r->getAttribute('title'),
            'body_en' => $r->getAttribute('body_en'),
            'body_fr' => $r->getAttribute('body_fr'),
            ...Localized::present($r, ['body']),
            'active' => (bool) $r->getAttribute('active'),
        ];
    }

    private function find(string $publicId): SupportChat
    {
        return $this->chatsInMyCities()->where('public_id', $publicId)->with('messages')
            ->firstOr(fn () => throw DomainException::of(ErrorCode::NotFound));
    }

    /**
     * Chats an administrator limited to cities may see (tracker B1): those
     * about an order in their cities, and those about no order at all,
     * which belong to everyone.
     *
     * @return Builder<SupportChat>
     */
    private function chatsInMyCities(): Builder
    {
        return app(AdminCityScope::class)->restrict(SupportChat::query(), request()->user(), 'order.branch.city_id', orUnlinked: true);
    }
}
