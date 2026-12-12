<?php

declare(strict_types=1);

namespace App\Application\Integrations;

use App\Models\Branch;
use App\Models\MenuItem;
use Carbon\CarbonImmutable;

/**
 * What a POS may change about its store: busy mode, a pause (closed for a
 * while, or until reopened), and dishes paused until a time.
 *
 * An interface so the POS API does not depend on how the branch stores it:
 * busy mode and closures are being rebuilt in the restaurant operations
 * work (closeout/restaurant-ops). CurrentStoreControls implements it against
 * today's branch fields (busy_extra_minutes, busy_until, branch_closures,
 * branch_menu_items); when the Catalogue module offers its own service, the
 * binding in AppServiceProvider points here at that instead and the POS API
 * is unchanged.
 */
interface StoreControls
{
    /** Store states a POS reads (store.status_changed, GET .../store). */
    public const OPEN = 'open';

    public const BUSY = 'busy';

    public const PAUSED = 'paused';

    public const CLOSED = 'closed';

    public const UNAVAILABLE = 'unavailable';

    /**
     * @return array{status: string, opens_at: ?string, busy: ?array{extra_minutes: int, until: ?string}, paused_until: ?string}
     */
    public function state(Branch $branch): array;

    /** Longer waits for a while: extra minutes on every order, for so long. */
    public function setBusy(Branch $branch, int $extraMinutes, int $forMinutes, string $who): void;

    public function endBusy(Branch $branch, string $who): void;

    /** No orders until $until, or until resumed when null. */
    public function pause(Branch $branch, ?CarbonImmutable $until, string $reason, string $who): void;

    /** Ends a pause in force. False when there was none. */
    public function resume(Branch $branch, string $who): bool;

    /** A dish cannot be ordered at this branch until $until, or until unpaused when null. */
    public function snooze(Branch $branch, MenuItem $item, ?CarbonImmutable $until): void;

    public function unsnooze(Branch $branch, MenuItem $item): void;
}
