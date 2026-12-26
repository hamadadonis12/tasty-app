<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Chat;

use App\Application\Deliveries\RestaurantChat;
use App\Application\Restaurants\RestaurantAccess;
use App\Domain\Orders\OrderContactFacts;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Delivery;
use App\Models\Driver;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Messages between a restaurant and an order's driver or customer
 * (RestaurantChat). Three doors:
 * - the restaurant portal, per order and thread ("driver" or "customer");
 * - the driver app, from the delivery: the restaurant thread;
 * - the customer app, from the order: answering the restaurant (the
 *   customer never writes first).
 */
final class RestaurantChatController extends Controller
{
    public function __construct(private readonly RestaurantChat $chat) {}

    // ---------------------------------------------------------- restaurant --

    public function ownerShow(Request $request, string $order, string $thread): JsonResponse
    {
        $model = $this->ownerOrder($request, $order);
        $validated = $request->validate(['after' => ['nullable', 'integer', 'min:0']]);

        return ApiResponse::data($this->chat->conversation($model, $thread, 'restaurant', (int) ($validated['after'] ?? 0))
            + ['unread_by_thread' => $this->chat->restaurantUnread($model)]);
    }

    public function ownerSend(Request $request, string $order, string $thread): JsonResponse
    {
        return $this->send($request, $this->ownerOrder($request, $order), $thread, 'restaurant', null);
    }

    public function ownerRead(Request $request, string $order, string $thread): JsonResponse
    {
        $model = $this->ownerOrder($request, $order);
        $validated = $request->validate(['up_to' => ['required', 'integer', 'min:1']]);
        $this->chat->markRead($model, $thread, 'restaurant', (int) $validated['up_to']);

        return ApiResponse::data(['unread_by_thread' => $this->chat->restaurantUnread($model)]);
    }

    // -------------------------------------------------------------- driver --

    public function driverShow(Request $request, string $delivery): JsonResponse
    {
        [$order, $model] = $this->driverOrder($request, $delivery);
        $validated = $request->validate(['after' => ['nullable', 'integer', 'min:0']]);

        return ApiResponse::data($this->chat->conversation($order, 'driver', 'driver', (int) ($validated['after'] ?? 0), $model));
    }

    public function driverSend(Request $request, string $delivery): JsonResponse
    {
        [$order, $model] = $this->driverOrder($request, $delivery);

        return $this->send($request, $order, 'driver', 'driver', $model);
    }

    public function driverRead(Request $request, string $delivery): JsonResponse
    {
        [$order, $model] = $this->driverOrder($request, $delivery);
        $validated = $request->validate(['up_to' => ['required', 'integer', 'min:1']]);
        $this->chat->markRead($order, 'driver', 'driver', (int) $validated['up_to'], $model);

        return ApiResponse::data(['unread' => $this->chat->unread($order, 'driver', 'driver', $model)]);
    }

    // ------------------------------------------------------------ customer --

    public function customerShow(Request $request, string $order): JsonResponse
    {
        $model = $this->chat->orderForCustomer(self::user($request), $order);
        $validated = $request->validate(['after' => ['nullable', 'integer', 'min:0']]);

        return ApiResponse::data($this->chat->conversation($model, 'customer', 'customer', (int) ($validated['after'] ?? 0)));
    }

    public function customerSend(Request $request, string $order): JsonResponse
    {
        return $this->send($request, $this->chat->orderForCustomer(self::user($request), $order), 'customer', 'customer', null);
    }

    public function customerRead(Request $request, string $order): JsonResponse
    {
        $model = $this->chat->orderForCustomer(self::user($request), $order);
        $validated = $request->validate(['up_to' => ['required', 'integer', 'min:1']]);
        $this->chat->markRead($model, 'customer', 'customer', (int) $validated['up_to']);

        return ApiResponse::data(['unread' => $this->chat->unread($model, 'customer', 'customer', null)]);
    }

    // -------------------------------------------------------------- shared --

    private function send(Request $request, OrderContactFacts $order, string $thread, string $role, ?Delivery $delivery): JsonResponse
    {
        $validated = $request->validate([
            'text' => ['nullable', 'required_without:quick_reply', 'string', 'max:'.(int) config('chat.max_chars', 500)],
            'quick_reply' => ['nullable', 'required_without:text', 'string', Rule::in(RestaurantChat::QUICK_REPLIES["{$role}.{$thread}"] ?? [])],
            'client_id' => ['nullable', 'uuid'],
        ]);

        $message = $this->chat->send(
            $order,
            $thread,
            $role,
            self::user($request),
            isset($validated['text']) ? (string) $validated['text'] : null,
            isset($validated['quick_reply']) ? (string) $validated['quick_reply'] : null,
            isset($validated['client_id']) ? (string) $validated['client_id'] : null,
            $delivery,
        );

        return ApiResponse::data(RestaurantChat::present($message, $role), status: 201);
    }

    /** An order of a branch this person works at, if they may see its orders. */
    private function ownerOrder(Request $request, string $order): OrderContactFacts
    {
        $model = $this->chat->orderForBranch($order);
        $user = self::user($request);
        $branch = Branch::query()->find($model->branchId);

        if ($branch === null || ! app(RestaurantAccess::class)->canAccessBranch($user, $branch)) {
            throw DomainException::of(ErrorCode::NotFound);
        }
        Gate::forUser($user)->authorize('viewOrders', $branch);

        return $model;
    }

    /** @return array{0: OrderContactFacts, 1: Delivery} */
    private function driverOrder(Request $request, string $delivery): array
    {
        /** @var Driver $driver */
        $driver = $request->attributes->get('driver');

        return $this->chat->orderForDriver($driver, $delivery);
    }

    private static function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
