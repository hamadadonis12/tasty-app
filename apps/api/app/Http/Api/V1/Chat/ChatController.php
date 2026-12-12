<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Chat;

use App\Application\Deliveries\DeliveryChat;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Chat between an order's customer and its driver (docs/ops/order-chat.md).
 *
 * The customer writes from their order, the driver from their delivery; the
 * same four actions on each side: read the conversation, send a message
 * (text or a quick reply), mark messages read, and say "typing". Every
 * answer names the other person by first name only; no phone number is ever
 * sent, and numbers typed into a message are hidden.
 */
final class ChatController extends Controller
{
    public function __construct(private readonly DeliveryChat $chat) {}

    // ------------------------------------------------------------ customer --

    public function customerShow(Request $request, string $order): JsonResponse
    {
        return $this->show($request, $this->customerDelivery($request, $order), 'customer');
    }

    public function customerSend(Request $request, string $order): JsonResponse
    {
        return $this->send($request, $this->customerDelivery($request, $order), 'customer');
    }

    public function customerRead(Request $request, string $order): JsonResponse
    {
        return $this->read($request, $this->customerDelivery($request, $order), 'customer');
    }

    public function customerTyping(Request $request, string $order): JsonResponse
    {
        $this->chat->typing($this->customerDelivery($request, $order), 'customer');

        return ApiResponse::data(['ok' => true]);
    }

    // -------------------------------------------------------------- driver --

    public function driverShow(Request $request, string $delivery): JsonResponse
    {
        return $this->show($request, $this->driverDelivery($request, $delivery), 'driver');
    }

    public function driverSend(Request $request, string $delivery): JsonResponse
    {
        return $this->send($request, $this->driverDelivery($request, $delivery), 'driver');
    }

    public function driverRead(Request $request, string $delivery): JsonResponse
    {
        return $this->read($request, $this->driverDelivery($request, $delivery), 'driver');
    }

    public function driverTyping(Request $request, string $delivery): JsonResponse
    {
        $this->chat->typing($this->driverDelivery($request, $delivery), 'driver');

        return ApiResponse::data(['ok' => true]);
    }

    // ------------------------------------------------------------- shared --

    /** The conversation; with ?after=<id> only the newer messages. */
    private function show(Request $request, Delivery $delivery, string $role): JsonResponse
    {
        $validated = $request->validate(['after' => ['nullable', 'integer', 'min:0']]);

        return ApiResponse::data($this->chat->conversation($delivery, $role, (int) ($validated['after'] ?? 0)));
    }

    private function send(Request $request, Delivery $delivery, string $role): JsonResponse
    {
        $validated = $request->validate([
            'text' => ['nullable', 'required_without:quick_reply', 'string', 'max:'.(int) config('chat.max_chars', 500)],
            'quick_reply' => ['nullable', 'required_without:text', 'string', Rule::in(DeliveryChat::QUICK_REPLIES[$role])],
            'client_id' => ['nullable', 'uuid'],
        ]);

        $message = $this->chat->send(
            $delivery,
            $role,
            self::user($request),
            isset($validated['text']) ? (string) $validated['text'] : null,
            isset($validated['quick_reply']) ? (string) $validated['quick_reply'] : null,
            isset($validated['client_id']) ? (string) $validated['client_id'] : null,
        );

        return ApiResponse::data(DeliveryChat::present($message, $role), status: 201);
    }

    private function read(Request $request, Delivery $delivery, string $role): JsonResponse
    {
        $validated = $request->validate(['up_to' => ['required', 'integer', 'min:1']]);
        $this->chat->markRead($delivery, $role, (int) $validated['up_to']);

        return ApiResponse::data(['unread' => $this->chat->unread($delivery, $role)]);
    }

    private function customerDelivery(Request $request, string $order): Delivery
    {
        return $this->chat->forCustomer(self::user($request), $order);
    }

    private function driverDelivery(Request $request, string $delivery): Delivery
    {
        /** @var Driver $driver */
        $driver = $request->attributes->get('driver');

        return $this->chat->forDriver($driver, $delivery);
    }

    private static function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
