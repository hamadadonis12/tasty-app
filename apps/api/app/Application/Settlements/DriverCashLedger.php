<?php

declare(strict_types=1);

namespace App\Application\Settlements;

use App\Application\Audit\AuditLogger;
use App\Application\Money\ExchangeRates;
use App\Domain\Deliveries\DriverCash;
use App\Domain\Shared\Currency;
use App\Domain\Shared\ErrorCode;
use App\Domain\Shared\Exceptions\DomainException;
use App\Domain\Shared\Money;
use App\Models\DriverCashEntry;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The cash drivers hold for TastyLife (review F4).
 *
 * Handover recorded the cash a driver took at the door, but nothing ever
 * counted it again: the driver's statement paid their earnings in full and
 * the cash stayed with them unless someone matched it by hand. Now:
 *
 *  - cash taken at the door is a `collected` entry (+);
 *  - cash given to an administrator is a `handed_in` entry (-), audited;
 *  - when a statement is made, what the driver still holds is taken off the
 *    payout, up to the payout, as a `deducted` entry (-).
 *
 * The balance is the sum of the entries, never a stored number. Changes to
 * one driver's cash are serialised by a transaction-scoped advisory lock, so
 * a hand-in and a statement run at the same moment cannot both spend the
 * same balance.
 */
final class DriverCashLedger implements DriverCash
{
    /** pg advisory lock namespace: "DCAS". */
    private const LOCK_NAMESPACE = 0x44434153;

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly ExchangeRates $rates,
    ) {}

    public function collected(int $driverId, int $orderId, int $amountMinor, string $currency): void
    {
        if ($amountMinor <= 0) {
            return;
        }

        try {
            // A savepoint of its own: a repeat is refused by the unique
            // index without spoiling the handover's transaction.
            DB::transaction(fn () => DriverCashEntry::create([
                'driver_id' => $driverId,
                'kind' => 'collected',
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'order_id' => $orderId,
                'occurred_at' => now(),
                'created_at' => now(),
            ]));
        } catch (QueryException $e) {
            if (($e->errorInfo[0] ?? null) !== '23505') {
                throw $e;
            }
        }
    }

    public function heldBy(int $driverId): array
    {
        return DriverCashEntry::query()
            ->where('driver_id', $driverId)
            ->groupBy('currency')
            ->orderBy('currency')
            ->selectRaw('currency, sum(amount_minor) as held')
            ->pluck('held', 'currency')
            ->map(fn ($held): int => (int) $held)
            ->filter(fn (int $held): bool => $held !== 0)
            ->all();
    }

    /** What the driver holds in one currency. */
    public function heldIn(int $driverId, string $currency): int
    {
        return (int) DriverCashEntry::query()->where('driver_id', $driverId)->where('currency', $currency)->sum('amount_minor');
    }

    /**
     * An administrator received cash from a driver. Never more than the
     * driver holds: a larger amount is a typing mistake or a different
     * matter (an adjustment), not a hand-in.
     */
    public function handIn(int $driverId, int $amountMinor, string $currency, User $actor, ?string $note): DriverCashEntry
    {
        if ($amountMinor <= 0) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['amount_minor' => [__('Enter the amount handed in.')]]);
        }

        return DB::transaction(function () use ($driverId, $amountMinor, $currency, $actor, $note): DriverCashEntry {
            $this->lock($driverId);
            $held = $this->heldIn($driverId, $currency);

            if ($amountMinor > $held) {
                throw DomainException::of(ErrorCode::ValidationFailed, [
                    'amount_minor' => [__('The driver holds only :amount in this currency.', ['amount' => number_format(intdiv(max(0, $held), 100), 0, ',', ' ')])],
                    'held_minor' => $held,
                ]);
            }

            $entry = DriverCashEntry::create([
                'driver_id' => $driverId,
                'kind' => 'handed_in',
                'amount_minor' => -$amountMinor,
                'currency' => $currency,
                'actor_id' => $actor->getKey(),
                'note' => $note,
                'occurred_at' => now(),
                'created_at' => now(),
            ]);

            $this->audit->record('driver_cash.handed_in', $entry, $actor, $note, ['held_minor' => $held], [
                'held_minor' => $held - $amountMinor,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'driver_id' => $driverId,
            ]);

            return $entry;
        });
    }

    /**
     * The driver gave cash to their fleet partner (docs/fleet/README.md).
     * Their balance goes down exactly as for a hand-in to TastyLife; the
     * fleet now holds it (FleetCash). Never more than the driver holds.
     * Called inside FleetCash's transaction.
     */
    public function handedToFleet(int $driverId, int $fleetId, int $amountMinor, string $currency, User $actor, ?string $note): DriverCashEntry
    {
        if ($amountMinor <= 0) {
            throw DomainException::of(ErrorCode::ValidationFailed, ['amount_minor' => [__('Enter the amount handed in.')]]);
        }

        $this->lock($driverId);
        $held = $this->heldIn($driverId, $currency);

        if ($amountMinor > $held) {
            throw DomainException::of(ErrorCode::ValidationFailed, [
                'amount_minor' => [__('The driver holds only :amount in this currency.', ['amount' => number_format(intdiv(max(0, $held), 100), 0, ',', ' ')])],
                'held_minor' => $held,
            ]);
        }

        return DriverCashEntry::create([
            'driver_id' => $driverId,
            'kind' => 'handed_to_fleet',
            'fleet_partner_id' => $fleetId,
            'amount_minor' => -$amountMinor,
            'currency' => $currency,
            'actor_id' => $actor->getKey(),
            'note' => $note,
            'occurred_at' => now(),
            'created_at' => now(),
        ]);
    }

    /**
     * Take what the driver holds off a statement's payout, up to the payout.
     * Called inside the statement's transaction.
     *
     * Cash in the statement's own currency goes first. Cash held in another
     * currency (orders are taken in francs; a city may pay its drivers in
     * dollars) is converted at the administrators' rate in force now
     * (ExchangeRates) and set against what is left of the payout; the
     * ledger entry stays in the currency the cash is in, and the rate is
     * noted on it (PR #50 review 3). With no rate entered for the pair, that
     * cash is not deducted and stays on the driver's balance, with a warning
     * for operations.
     *
     * @return list<array{currency: string, held_minor: int, statement_minor: int, rate: ?string}>
     */
    public function deductFrom(int $driverId, string $currency, int $payableMinor, int $statementId): array
    {
        $this->lock($driverId);

        $left = max(0, $payableMinor);
        $taken = [];
        $held = $this->heldBy($driverId);
        // The statement's currency first, then the others in a fixed order.
        uksort($held, fn (string $a, string $b): int => [$a !== $currency, $a] <=> [$b !== $currency, $b]);

        foreach ($held as $heldCurrency => $amount) {
            if ($left <= 0 || $amount <= 0) {
                break;
            }

            if ($heldCurrency === $currency) {
                $deductHeld = min($amount, $left);
                $deductStatement = $deductHeld;
                $rate = null;
            } else {
                $from = Currency::from($heldCurrency);
                $to = Currency::from($currency);
                $rateValue = $this->rates->rateFor($from, $to);

                if ($rateValue === null) {
                    Log::warning('Driver cash in another currency was not set against the statement: no exchange rate entered.', [
                        'driver_id' => $driverId, 'held_currency' => $heldCurrency, 'statement_currency' => $currency,
                    ]);

                    continue;
                }

                $value = $this->rates->convert(Money::of($amount, $from), $to)->minor;

                if ($value <= $left) {
                    $deductHeld = $amount;
                    $deductStatement = $value;
                } else {
                    $deductStatement = $left;
                    $deductHeld = min($amount, $this->rates->convert(Money::of($left, $to), $from)->minor);
                }
                // Written the way administrators enter it: 1 USD = 2850 CDF.
                $shown = (string) ($this->rates->rateFor($to, $from) ?? $rateValue);
                if (str_contains($shown, '.')) {
                    $shown = rtrim(rtrim($shown, '0'), '.');
                }
                $rate = '1 '.$currency.' = '.$shown.' '.$heldCurrency;
            }

            if ($deductHeld <= 0 || $deductStatement <= 0) {
                continue;
            }

            DriverCashEntry::create([
                'driver_id' => $driverId,
                'kind' => 'deducted',
                'amount_minor' => -$deductHeld,
                'currency' => $heldCurrency,
                'settlement_statement_id' => $statementId,
                'note' => $rate === null ? null : "Converted at {$rate}",
                'occurred_at' => now(),
                'created_at' => now(),
            ]);

            $left -= $deductStatement;
            $taken[] = ['currency' => $heldCurrency, 'held_minor' => $deductHeld, 'statement_minor' => $deductStatement, 'rate' => $rate];
        }

        return $taken;
    }

    /**
     * The driver's entries, newest first.
     *
     * @return list<array{id: string, kind: string, amount_minor: int, currency: string, order_reference: ?string, statement_number: ?string, note: ?string, recorded_by: ?string, occurred_at: ?string}>
     */
    public function entriesFor(int $driverId, int $limit = 50): array
    {
        return DriverCashEntry::query()
            ->where('driver_id', $driverId)
            ->with(['order:id,reference', 'statement:id,number', 'actor:id,name'])
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (DriverCashEntry $e): array => [
                'id' => (string) $e->getAttribute('public_id'),
                'kind' => (string) $e->getAttribute('kind'),
                'amount_minor' => (int) $e->getAttribute('amount_minor'),
                'currency' => (string) $e->getAttribute('currency'),
                'order_reference' => $e->getRelationValue('order')?->getAttribute('reference'),
                'statement_number' => $e->getRelationValue('statement')?->getAttribute('number'),
                'note' => $e->getAttribute('note'),
                'recorded_by' => $e->getRelationValue('actor')?->getAttribute('name'),
                'occurred_at' => $e->getAttribute('occurred_at')?->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    public function recentHandIns(int $driverId, int $limit = 5): array
    {
        return DriverCashEntry::query()->where('driver_id', $driverId)->whereIn('kind', ['handed_in', 'handed_to_fleet'])
            ->orderByDesc('occurred_at')->orderByDesc('id')->limit($limit)->get()
            ->map(fn (DriverCashEntry $e): array => [
                'to' => $e->getAttribute('kind') === 'handed_to_fleet' ? 'company' : 'tastylife',
                'amount_minor' => abs((int) $e->getAttribute('amount_minor')),
                'currency' => (string) $e->getAttribute('currency'),
                'at' => $e->getAttribute('occurred_at')?->toIso8601String(),
            ])->values()->all();
    }

    private function lock(int $driverId): void
    {
        DB::select('select pg_advisory_xact_lock(?, ?)', [self::LOCK_NAMESPACE, $driverId]);
    }
}
