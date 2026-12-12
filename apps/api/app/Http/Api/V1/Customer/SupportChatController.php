<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Customer;

use App\Application\Support\ChatCustomerDirectory;
use App\Application\Support\SupportChats;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\SupportChat;
use App\Models\SupportChatMessage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Live chat with support, from the customer app (close-out).
 *
 * GET shows the customer's open chat (or the last closed one, so they can
 * read how it ended); POST writes into it, opening one when none is open.
 * The customer sees their own messages, support's answers and when the chat
 * was taken or closed - never support's internal notes or who else looked.
 */
final class SupportChatController extends Controller
{
    public function __construct(
        private readonly SupportChats $chats,
        private readonly ChatCustomerDirectory $customers,
    ) {}

    public function show(Request $request): JsonResponse
    {
        $userId = (int) $request->user()->id;
        $chat = $this->chats->openFor($userId)
            ?? SupportChat::query()->where('user_id', $userId)->orderByDesc('id')->first();

        return ApiResponse::data($chat === null ? null : $this->present($chat));
    }

    public function write(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
            'order_id' => ['nullable', 'uuid'],
            'topic' => ['nullable', Rule::in(SupportChats::TOPICS)],
        ]);

        if ($this->customers->profile((int) $request->user()->id) === null) {
            throw DomainException::of(ErrorCode::Forbidden);
        }

        $orderId = null;
        if (isset($validated['order_id'])) {
            $order = $this->customers->ownOrder((int) $request->user()->id, $validated['order_id'])
                ?? throw DomainException::of(ErrorCode::NotFound);
            $orderId = $order['id'];
        }

        $chat = $this->chats->customerWrites($request->user(), $validated['body'], $orderId, $validated['topic'] ?? null, app()->getLocale());

        return ApiResponse::data($this->present($chat->fresh() ?? $chat), status: 201);
    }

    /** @return array<string, mixed> */
    private function present(SupportChat $chat): array
    {
        return [
            'id' => $chat->public_id,
            'reference' => $chat->reference,
            'status' => $chat->getAttribute('status'),
            'outcome' => $chat->getAttribute('outcome'),
            'opened_at' => $chat->getAttribute('created_at')?->toIso8601String(),
            'closed_at' => $chat->closed_at?->toIso8601String(),
            'messages' => $chat->messages()->get()->map(fn (SupportChatMessage $m): array => [
                'id' => $m->public_id,
                'author' => $m->getAttribute('author'),
                // System lines are codes ("taken", "closed:resolved"); the app words them.
                'body' => $m->getAttribute('body'),
                'at' => $m->getAttribute('created_at')?->toIso8601String(),
            ])->values()->all(),
        ];
    }
}
