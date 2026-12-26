<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Calls;

use App\Application\Deliveries\CallIceServers;
use App\Application\Deliveries\DeliveryCalls;
use App\Application\Restaurants\RestaurantAccess;
use App\Domain\Orders\OrderContacts;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\CallSession;
use App\Models\CallSignal;
use App\Models\Driver;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * In-app calls between an order's customer and its driver, over the internet,
 * never by phone number (docs/ops/in-app-calls.md).
 *
 * The customer starts one from their order, the driver from their delivery;
 * after that both use the same /calls/{call} routes, which answer only the
 * two people on the call. Every answer carries the first name of the other
 * person and nothing else about them.
 *
 * How the phones connect: while a call is live each side posts its WebRTC
 * messages to /calls/{call}/signals and reads the other side's from the same
 * place (the socket says when something is waiting). The sound then goes
 * phone to phone, or through our relay server; it never reaches this API.
 */
final class CallController extends Controller
{
    public function __construct(
        private readonly DeliveryCalls $calls,
        private readonly CallIceServers $ice,
    ) {}

    /** The customer calls the driver of their order. */
    public function startForOrder(Request $request, string $order): JsonResponse
    {
        $user = self::user($request);
        $call = $this->calls->startAsCustomer($user, $order);

        return ApiResponse::data($this->present($call, 'customer', $user, true), status: 201);
    }

    /** The driver calls the customer of their delivery. */
    public function startForDelivery(Request $request, string $delivery): JsonResponse
    {
        /** @var Driver $driver */
        $driver = $request->attributes->get('driver');
        $call = $this->calls->startAsDriver($driver, $delivery);

        return ApiResponse::data($this->present($call, 'driver', self::user($request), true), status: 201);
    }

    /**
     * The call ringing for me, or the one I am in. `data` is null when there
     * is none. An app opened from a call notification asks here.
     */
    /** Someone at the branch calls the order's driver or customer. */
    public function startFromRestaurant(Request $request, string $order, string $who): JsonResponse
    {
        $user = self::user($request);
        $model = app(OrderContacts::class)->byPublicId($order);
        $branch = $model === null ? null : Branch::query()->find($model->branchId);

        if ($model === null || $branch === null || ! app(RestaurantAccess::class)->canAccessBranch($user, $branch)) {
            throw DomainException::of(ErrorCode::NotFound);
        }
        Gate::forUser($user)->authorize('viewOrders', $branch);

        $call = $this->calls->startAsRestaurant($user, $model, $who);

        return ApiResponse::data($this->present($call, 'restaurant', $user, true), status: 201);
    }

    /** The driver calls the restaurant: the branch rings. */
    public function callRestaurant(Request $request, string $delivery): JsonResponse
    {
        $driver = $request->attributes->get('driver');
        $call = $this->calls->startDriverToRestaurant($driver, $delivery);

        return ApiResponse::data($this->present($call, 'driver', self::user($request), true), status: 201);
    }

    public function current(Request $request): JsonResponse
    {
        $user = self::user($request);
        $call = $this->calls->current($user, $this->branchIds($user));
        $role = $call === null ? null : ($call->roleOf((int) $user->getKey()) ?? ($call->ringsAtBranch() ? 'restaurant' : null));

        return ApiResponse::data($call === null || $role === null ? null : $this->present($call, $role, $user, true));
    }

    public function show(Request $request, string $call): JsonResponse
    {
        $user = self::user($request);
        [$model, $role] = $this->calls->find($user, $call, $this->branchIds($user));

        return ApiResponse::data($this->present($model, $role, $user, $model->isLive()));
    }

    public function accept(Request $request, string $call): JsonResponse
    {
        $user = self::user($request);
        [$model, $role] = $this->calls->find($user, $call, $this->branchIds($user));

        return ApiResponse::data($this->present($this->calls->accept($model, $role, $user), $role, $user, true));
    }

    public function decline(Request $request, string $call): JsonResponse
    {
        $user = self::user($request);
        [$model, $role] = $this->calls->find($user, $call, $this->branchIds($user));

        return ApiResponse::data($this->present($this->calls->decline($model, $role, $user), $role, $user, false));
    }

    /** Hang up. `reason`: hangup (default), failed (could not connect) or network (lost). */
    public function end(Request $request, string $call): JsonResponse
    {
        $validated = $request->validate(['reason' => ['nullable', Rule::in(DeliveryCalls::END_REASONS)]]);
        $user = self::user($request);
        [$model, $role] = $this->calls->find($user, $call, $this->branchIds($user));

        $ended = $this->calls->end($model, $role, $user, (string) ($validated['reason'] ?? 'hangup'));

        return ApiResponse::data($this->present($ended, $role, $user, false));
    }

    /**
     * Send WebRTC messages to the other side: `signals` is a list of up to
     * 30 {kind: offer|answer|candidate, payload: string}.
     */
    public function sendSignals(Request $request, string $call): JsonResponse
    {
        $validated = $request->validate([
            'signals' => ['required', 'array', 'min:1', 'max:30'],
            'signals.*.kind' => ['required', Rule::in(DeliveryCalls::SIGNAL_KINDS)],
            'signals.*.payload' => ['required', 'string', 'max:'.(int) config('calls.signal_max_chars', 12000)],
        ]);
        $user = self::user($request);
        [$model, $role] = $this->calls->find($user, $call, $this->branchIds($user));

        /** @var list<array{kind: string, payload: string}> $signals */
        $signals = array_values(array_map(fn (array $s): array => ['kind' => (string) $s['kind'], 'payload' => (string) $s['payload']], $validated['signals']));
        $last = $this->calls->send($model, $role, $signals);

        return ApiResponse::data(['accepted' => count($signals), 'last_id' => $last], status: 201);
    }

    /**
     * The other side's WebRTC messages after `after` (a message id), with
     * the call's state. Read about once a second while connecting.
     */
    public function signals(Request $request, string $call): JsonResponse
    {
        $validated = $request->validate(['after' => ['nullable', 'integer', 'min:0']]);
        $user = self::user($request);
        [$model, $role] = $this->calls->find($user, $call, $this->branchIds($user));
        $after = (int) ($validated['after'] ?? 0);

        $received = $this->calls->received($model, $role, $after);

        return ApiResponse::data([
            'call' => $this->present($model, $role, $user, false),
            'signals' => $received->map(fn (CallSignal $s): array => [
                'id' => (int) $s->getKey(),
                'kind' => (string) $s->getAttribute('kind'),
                'payload' => (string) $s->getAttribute('payload'),
            ])->values()->all(),
            'last_id' => (int) ($received->last()?->getKey() ?? $after),
        ]);
    }

    /**
     * One call as one of its two people sees it.
     *
     * @return array<string, mixed>
     */
    private function present(CallSession $call, string $role, User $user, bool $withIce): array
    {
        $order = app(OrderContacts::class)->byId((int) $call->getAttribute('order_id'));
        $delivery = $call->delivery()->with('driver.user')->first();
        $other = $call->otherSide($role);
        $otherName = match ($other) {
            'customer' => DeliveryCalls::firstName($order?->customerName ?? ''),
            'driver' => DeliveryCalls::firstName((string) ($delivery?->getRelationValue('driver')?->getRelationValue('user')?->getAttribute('name') ?? '')),
            // The restaurant is its branch's name.
            default => $order?->branchName ?? '',
        };

        $presented = [
            'id' => (string) $call->public_id,
            'status' => $call->status(),
            // Whether I started it or am being called.
            'direction' => $role === $call->callerRole() ? 'outgoing' : 'incoming',
            'me' => $role,
            'other' => [
                'role' => $other,
                'first_name' => $otherName,
            ],
            'delivery_id' => $role === 'driver' ? (string) $delivery?->getAttribute('public_id') : null,
            'order_id' => $role !== 'driver' ? $order?->publicId : null,
            'order_reference' => $order?->reference ?? '',
            'ringing_until' => $call->ringing_until->toIso8601String(),
            'answered_at' => $call->answered_at?->toIso8601String(),
            'ended_at' => $call->ended_at?->toIso8601String(),
            'end_reason' => $call->getAttribute('end_reason'),
            'duration_seconds' => $call->getAttribute('duration_seconds'),
        ];

        if ($withIce && $call->isLive()) {
            // Where to connect through, with a password that expires.
            $presented['connection'] = $this->ice->for($user);
        }

        return $presented;
    }

    /** @return list<int> the branches this person works at (none for customers and drivers) */
    private function branchIds(User $user): array
    {
        return array_map('intval', app(RestaurantAccess::class)->branchIdsFor($user));
    }

    private static function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }
}
