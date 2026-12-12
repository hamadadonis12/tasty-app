<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Pos;

use App\Application\Integrations\PosPayloads;
use App\Application\Integrations\PosWebhooks;
use App\Application\Integrations\StoreControls;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Http\Api\V1\Support\ApiResponse;
use App\Http\Controllers\Controller;
use App\Models\MenuItem;
use App\Models\MenuItemModifier;
use App\Models\PosConnection;
use Carbon\CarbonImmutable;
use Dedoc\Scramble\Attributes\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * POS API: the location and its store - status, busy mode, pause, and dishes
 * paused until a time (docs/integrations/pos-api.md, "Store").
 *
 * On a sandbox location the changes are checked and answered, and nothing
 * real changes: the answer and the store.status_changed event show the
 * state the POS asked for.
 */
#[Group('POS integration', 'The API a restaurant\'s POS uses: orders, store status and menu push. Authenticated by a partner API key; docs/integrations/pos-api.md.')]
final class PosLocationController extends Controller
{
    use ResolvesPosConnection;

    public function __construct(
        private readonly StoreControls $store,
        private readonly PosWebhooks $webhooks,
    ) {}

    /**
     * The location: which branch, whether it is switched on, and the store's state.
     *
     * Call it first to check a key and a location id work together.
     */
    public function show(Request $request): JsonResponse
    {
        $connection = $this->connection($request);
        $branch = $this->branch($request);

        return ApiResponse::data([
            'location_id' => $connection->public_id,
            'environment' => $connection->environment,
            // pending: the restaurant has not switched it on yet; disabled: switched off.
            'status' => $connection->status,
            'auto_accept' => $connection->auto_accept,
            'external_location_id' => $connection->external_location_id,
            'branch' => [
                'name' => (string) $branch->name,
                'restaurant' => (string) $branch->getRelationValue('restaurant')?->getAttribute('name'),
                'currency' => (string) ($branch->getAttribute('currency') ?? 'CDF'),
                'timezone' => (string) $branch->getAttribute('timezone'),
            ],
            'store' => $this->storeState($connection, $request),
            'events' => PosPayloads::EVENT_TYPES,
        ]);
    }

    /**
     * Tell TastyLife the POS's own id for this store (optional).
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate(['external_location_id' => ['nullable', 'string', 'max:100']]);
        $connection = $this->connection($request);
        $connection->forceFill(['external_location_id' => $validated['external_location_id'] ?? null])->save();

        return $this->show($request);
    }

    /** The store's state: open, busy, paused, closed or unavailable. */
    public function store(Request $request): JsonResponse
    {
        return ApiResponse::data($this->storeState($this->connection($request), $request));
    }

    /**
     * Open or pause the store.
     *
     * `closed` pauses new orders until `until` (ISO 8601), or until the POS
     * sends `open`, when `until` is left out. `open` ends a pause; it does not
     * open a store outside its opening hours.
     */
    public function setStatus(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(['open', 'closed'])],
            'until' => ['nullable', 'date', 'after:now'],
            'reason' => ['nullable', 'string', 'max:200'],
        ]);
        $connection = $this->connection($request);

        if ($connection->isSandbox()) {
            $state = ['status' => $validated['status'] === 'open' ? StoreControls::OPEN : StoreControls::PAUSED, 'opens_at' => null, 'busy' => null,
                'paused_until' => $validated['status'] === 'open' ? null : ($validated['until'] ?? null)];

            return ApiResponse::data($this->sandboxStore($connection, $state));
        }

        $branch = $this->branch($request);

        if ($validated['status'] === 'closed') {
            $until = isset($validated['until']) ? CarbonImmutable::parse((string) $validated['until']) : null;
            $this->store->pause($branch, $until, (string) ($validated['reason'] ?? 'Paused from the POS'), $this->who($request));
        } else {
            $this->store->resume($branch, $this->who($request));
        }

        return ApiResponse::data($this->store->state($branch->fresh() ?? $branch));
    }

    /**
     * Busy mode: `extra_minutes` more on every order's wait, for `minutes`.
     *
     * Customers see the longer wait before they order; it ends by itself.
     */
    public function setBusy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'extra_minutes' => ['required', 'integer', 'between:5,'.(int) config('orders.busy_max_extra_minutes', 90)],
            'minutes' => ['required', 'integer', 'between:5,'.((int) config('orders.busy_max_hours', 12) * 60)],
        ]);
        $connection = $this->connection($request);

        if ($connection->isSandbox()) {
            return ApiResponse::data($this->sandboxStore($connection, ['status' => StoreControls::BUSY, 'opens_at' => null,
                'busy' => ['extra_minutes' => (int) $validated['extra_minutes'], 'until' => now()->addMinutes((int) $validated['minutes'])->toIso8601String()],
                'paused_until' => null]));
        }

        $branch = $this->branch($request);
        $this->store->setBusy($branch, (int) $validated['extra_minutes'], (int) $validated['minutes'], $this->who($request));

        return ApiResponse::data($this->store->state($branch->fresh() ?? $branch));
    }

    /** Ends busy mode. */
    public function endBusy(Request $request): JsonResponse
    {
        $connection = $this->connection($request);

        if ($connection->isSandbox()) {
            return ApiResponse::data($this->sandboxStore($connection, ['status' => StoreControls::OPEN, 'opens_at' => null, 'busy' => null, 'paused_until' => null]));
        }

        $branch = $this->branch($request);
        $this->store->endBusy($branch, $this->who($request));

        return ApiResponse::data($this->store->state($branch->fresh() ?? $branch));
    }

    /**
     * Pause dishes (snooze) by PLU until `until`, or until unpaused.
     *
     * PLUs are the `external_id`s of a menu push. Unknown PLUs are listed in
     * `not_found`; options cannot be paused per branch yet and are listed in
     * `not_supported`.
     */
    public function snooze(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'plus' => ['required', 'array', 'min:1', 'max:500'],
            'plus.*' => ['string', 'max:100', 'distinct'],
            'until' => ['nullable', 'date', 'after:now'],
        ]);

        return $this->availability($request, $validated['plus'], true, isset($validated['until']) ? CarbonImmutable::parse((string) $validated['until']) : null);
    }

    /** Make paused dishes available again, by PLU. */
    public function unsnooze(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'plus' => ['required', 'array', 'min:1', 'max:500'],
            'plus.*' => ['string', 'max:100', 'distinct'],
        ]);

        return $this->availability($request, $validated['plus'], false, null);
    }

    /** @param  list<string>  $plus */
    private function availability(Request $request, array $plus, bool $snooze, ?CarbonImmutable $until): JsonResponse
    {
        $connection = $this->connection($request);
        $branch = $this->branch($request);
        $items = MenuItem::query()
            ->whereHas('category', fn ($q) => $q->where('restaurant_id', $branch->restaurant_id))
            ->whereIn('external_id', $plus)->get()->keyBy('external_id');
        $options = MenuItemModifier::query()
            ->whereHas('group.item.category', fn ($q) => $q->where('restaurant_id', $branch->restaurant_id))
            ->whereIn('external_id', $plus)->pluck('external_id')->unique()->values()->all();

        $done = [];
        foreach ($plus as $plu) {
            $item = $items->get($plu);
            if (! $item instanceof MenuItem) {
                continue;
            }
            if (! $connection->isSandbox()) {
                $snooze ? $this->store->snooze($branch, $item, $until) : $this->store->unsnooze($branch, $item);
            }
            $done[] = $plu;
        }

        $notSupported = array_values(array_diff($options, $done));

        if ($done === [] && $notSupported === []) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['plus' => [__('None of these PLUs is on this location\'s menu. Push the menu first.')]]);
        }

        return ApiResponse::data([
            'snoozed' => $snooze ? $done : [],
            'unsnoozed' => $snooze ? [] : $done,
            'until' => $snooze ? $until?->toIso8601String() : null,
            'not_found' => array_values(array_diff($plus, $done, $notSupported)),
            'not_supported' => $notSupported,
            'applied' => ! $connection->isSandbox(),
        ]);
    }

    /**
     * A sandbox store change: remembered, and sent back as store.status_changed
     * as production would.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function sandboxStore(PosConnection $connection, array $state): array
    {
        $previous = $connection->last_store_status;
        $connection->forceFill(['last_store_status' => $state['status'], 'last_store_status_at' => now()])->save();

        if ($previous !== $state['status']) {
            $this->webhooks->queue($connection, PosPayloads::STORE_STATUS_CHANGED, ['previous' => $previous] + $state, 'store');
        }

        return $state;
    }

    /** @return array<string, mixed> */
    private function storeState(PosConnection $connection, Request $request): array
    {
        if ($connection->isSandbox()) {
            return ['status' => $connection->last_store_status ?? StoreControls::OPEN, 'opens_at' => null, 'busy' => null, 'paused_until' => null];
        }

        return $this->store->state($this->branch($request));
    }
}
