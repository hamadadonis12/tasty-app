<?php

declare(strict_types=1);

namespace App\Application\Settlements;

use App\Application\Audit\AuditLogger;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Models\FleetCashEntry;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The cash a fleet partner holds for TastyLife (docs/fleet/README.md).
 *
 * A fleet's drivers take cash at the door like anyone else's. The fleet may
 * collect it from them at its hub: the driver's balance goes down (a
 * 'handed_to_fleet' entry on the driver's ledger) and the fleet's goes up by
 * the same amount, in one transaction. The fleet then hands it in to
 * TastyLife, which an administrator records. The balance is the sum of the
 * entries, never a stored number; hand-ins to TastyLife are serialised per
 * fleet by an advisory lock, like the drivers' ledger.
 */
final class FleetCash
{
    /** pg advisory lock namespace: "FCAS". */
    private const LOCK_NAMESPACE = 0x46434153;

    public function __construct(
        private readonly DriverCashLedger $drivers,
        private readonly AuditLogger $audit,
    ) {}

    public function receiveFromDriver(int $fleetId, int $driverId, int $amountMinor, string $currency, User $actor, ?string $note): FleetCashEntry
    {
        return DB::transaction(function () use ($fleetId, $driverId, $amountMinor, $currency, $actor, $note): FleetCashEntry {
            $driverEntry = $this->drivers->handedToFleet($driverId, $fleetId, $amountMinor, $currency, $actor, $note);

            $entry = FleetCashEntry::create([
                'fleet_partner_id' => $fleetId,
                'kind' => 'received',
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'driver_id' => $driverId,
                'driver_cash_entry_id' => $driverEntry->id,
                'actor_id' => $actor->getKey(),
                'note' => $note,
                'occurred_at' => now(),
                'created_at' => now(),
            ]);

            $this->audit->record('fleet_cash.received', $entry, $actor, $note, after: [
                'driver_id' => $driverId,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
            ]);

            return $entry;
        });
    }

    /** An administrator received cash from the fleet. Never more than it holds. */
    public function handIn(int $fleetId, int $amountMinor, string $currency, User $actor, ?string $note): FleetCashEntry
    {
        if ($amountMinor <= 0) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['amount_minor' => [__('Enter the amount handed in.')]]);
        }

        return DB::transaction(function () use ($fleetId, $amountMinor, $currency, $actor, $note): FleetCashEntry {
            DB::select('select pg_advisory_xact_lock(?, ?)', [self::LOCK_NAMESPACE, $fleetId]);
            $held = $this->heldIn($fleetId, $currency);

            if ($amountMinor > $held) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'amount_minor' => [__('The fleet holds only :amount in this currency.', ['amount' => number_format(intdiv(max(0, $held), 100), 0, ',', ' ')])],
                    'held_minor' => $held,
                ]);
            }

            $entry = FleetCashEntry::create([
                'fleet_partner_id' => $fleetId,
                'kind' => 'handed_in',
                'amount_minor' => -$amountMinor,
                'currency' => $currency,
                'actor_id' => $actor->getKey(),
                'note' => $note,
                'occurred_at' => now(),
                'created_at' => now(),
            ]);

            $this->audit->record('fleet_cash.handed_in', $entry, $actor, $note, ['held_minor' => $held], [
                'held_minor' => $held - $amountMinor,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
            ]);

            return $entry;
        });
    }

    public function heldIn(int $fleetId, string $currency): int
    {
        return (int) FleetCashEntry::query()->where('fleet_partner_id', $fleetId)->where('currency', $currency)->sum('amount_minor');
    }

    /** @return array<string, int> currency => held, only the non-zero ones */
    public function heldBy(int $fleetId): array
    {
        return FleetCashEntry::query()->where('fleet_partner_id', $fleetId)->groupBy('currency')->orderBy('currency')
            ->selectRaw('currency, sum(amount_minor) as held')->pluck('held', 'currency')
            ->map(fn ($held): int => (int) $held)->filter(fn (int $held): bool => $held !== 0)->all();
    }

    /**
     * The fleet's latest movements, newest first.
     *
     * @return list<array{kind: string, amount_minor: int, currency: string, note: ?string, occurred_at: ?string, by: ?string}>
     */
    public function recent(int $fleetId, int $limit = 20): array
    {
        return FleetCashEntry::query()->where('fleet_partner_id', $fleetId)->with('actor:id,name')
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit($limit)->get()
            ->map(fn (FleetCashEntry $e): array => [
                'kind' => (string) $e->kind,
                'amount_minor' => $e->amount_minor,
                'currency' => (string) $e->currency,
                'note' => $e->note,
                'occurred_at' => $e->occurred_at?->toIso8601String(),
                'by' => $e->actor?->name,
            ])->values()->all();
    }
}
