<?php

declare(strict_types=1);

namespace App\Http\Api\V1\Resources;

use App\Application\Settlements\StatementCoverage;
use App\Domain\Disputes\DisputeReason;
use App\Models\CommissionRule;
use App\Models\Dispute;
use App\Models\DisputeEvent;
use App\Models\DisputePhoto;
use App\Models\SettlementLine;
use App\Models\SettlementStatement;

/**
 * Settlement statements, commission rules and disputes as the portals show
 * them (audit G-110, G-123). Every amount is minor units with its currency.
 */
final class FinancePresenter
{
    /**
     * @param  array<int, array{line_count: int, gross_minor: int, earliest_at: string}>|null  $earlier  StatementCoverage::earlier() for a page of statements; looked up when null
     * @return array<string, mixed>
     */
    public static function statement(SettlementStatement $s, bool $withLines = false, ?array $earlier = null): array
    {
        $party = $s->getAttribute('party_type') === 'restaurant'
            ? $s->getRelationValue('restaurant')?->getAttribute('name')
            : $s->getRelationValue('driver')?->getRelationValue('user')?->getAttribute('name');

        $out = [
            'id' => $s->getAttribute('public_id'),
            'number' => $s->getAttribute('number'),
            'party_type' => $s->getAttribute('party_type'),
            'party_id' => $s->getAttribute('party_type') === 'restaurant'
                ? $s->getRelationValue('restaurant')?->getAttribute('public_id')
                : $s->getRelationValue('driver')?->getAttribute('public_id'),
            'party_name' => $party,
            'currency' => $s->getAttribute('currency'),
            'period_start' => $s->getAttribute('period_start')?->toIso8601String(),
            'period_end' => $s->getAttribute('period_end')?->toIso8601String(),
            'line_count' => (int) $s->getAttribute('line_count'),
            'gross_minor' => (int) $s->getAttribute('gross_minor'),
            'commission_minor' => (int) $s->getAttribute('commission_minor'),
            'adjustments_minor' => (int) $s->getAttribute('adjustments_minor'),
            // Cash the party already holds (a restaurant's counter takings,
            // a driver's cash from customers), taken off the net (review F1, F4).
            'cash_held_minor' => (int) $s->getAttribute('cash_held_minor'),
            'offers_minor' => (int) $s->getAttribute('offers_minor'),
            'net_minor' => (int) $s->getAttribute('net_minor'),
            // Which way the money goes: to the party, or owed by it to
            // TastyLife when the net is negative.
            'balance' => match (true) {
                (int) $s->getAttribute('net_minor') > 0 => 'payable_to_party',
                (int) $s->getAttribute('net_minor') < 0 => 'owed_by_party',
                default => 'nothing_due',
            },
            'status' => $s->getAttribute('status'),
            'paid_at' => $s->getAttribute('paid_at')?->toIso8601String(),
            'payment_reference' => $s->getAttribute('payment_reference'),
            // Where a driver's pay goes, masked ("M-Pesa ••• 4521"); null for
            // a restaurant, or a driver with no verified account (G-121).
            'payout_destination' => $s->getAttribute('payout_destination'),
            /*
             * Orders (a driver's trips) on this statement from before its
             * period: not settled before, so settled now (QA S1). Null when
             * everything is from the period. The screens say "includes 412
             * orders from before this period, from 5 Nov".
             */
            'earlier' => $earlier === null ? StatementCoverage::earlierFor($s) : ($earlier[(int) $s->getKey()] ?? null),
            'created_at' => $s->getAttribute('created_at')?->toIso8601String(),
        ];

        if ($withLines) {
            $out['lines'] = SettlementLine::where('settlement_statement_id', $s->getKey())->orderBy('occurred_at')->orderBy('id')->get()
                ->map(fn (SettlementLine $l): array => [
                    'kind' => $l->getAttribute('kind'),
                    // Trade from before the statement's period (QA S1).
                    'before_period' => in_array($l->getAttribute('kind'), StatementCoverage::TRADE, true)
                        && $l->getAttribute('occurred_at') !== null && $s->getAttribute('period_start') !== null
                        && $l->getAttribute('occurred_at')->lt($s->getAttribute('period_start')),
                    'reference' => $l->getAttribute('reference'),
                    'occurred_at' => $l->getAttribute('occurred_at')?->toIso8601String(),
                    'gross_minor' => (int) $l->getAttribute('gross_minor'),
                    'commission_minor' => (int) $l->getAttribute('commission_minor'),
                    'adjustment_minor' => (int) $l->getAttribute('adjustment_minor'),
                    'cash_held_minor' => (int) $l->getAttribute('cash_held_minor'),
                    'offer_minor' => (int) $l->getAttribute('offer_minor'),
                    'net_minor' => (int) $l->getAttribute('net_minor'),
                ])->values()->all();
        }

        return $out;
    }

    /** @return array<string, mixed> */
    public static function rule(CommissionRule $r): array
    {
        return [
            'id' => $r->getAttribute('public_id'),
            'percent_bps' => (int) $r->getAttribute('percent_bps'),
            'fixed_minor' => (int) $r->getAttribute('fixed_minor'),
            'currency' => $r->getAttribute('currency'),
            'effective_from' => $r->getAttribute('effective_from')?->toIso8601String(),
            'effective_to' => $r->getAttribute('effective_to')?->toIso8601String(),
            'note' => $r->getAttribute('note'),
        ];
    }

    /**
     * A dispute as administrators or the restaurant see it.
     *
     * For the restaurant ($forRestaurant), administrators' internal notes are
     * left out and a customer is named by first name and last initial only
     * (review L5): admins write investigation notes there ("customer flagged
     * for refund abuse"), and a restaurant needs no customer's full name to
     * answer a complaint.
     *
     * @return array<string, mixed>
     */
    public static function dispute(Dispute $d, bool $withEvents = false, bool $forRestaurant = false): array
    {
        $order = $d->getRelationValue('order');

        $out = [
            'id' => $d->getAttribute('public_id'),
            'order_id' => $order?->getAttribute('public_id'),
            'order_reference' => $order?->getAttribute('reference'),
            'restaurant' => $order?->getAttribute('restaurant_name'),
            'opened_by_party' => $d->getAttribute('opened_by_party'),
            'reason_code' => $d->getAttribute('reason_code'),
            'reason' => DisputeReason::tryFrom((string) $d->getAttribute('reason_code'))?->label(),
            'description' => $d->getAttribute('description'),
            'status' => $d->getAttribute('status'),
            'assigned_to' => $d->getRelationValue('assignee')?->getAttribute('name'),
            'resolution_code' => $d->getAttribute('resolution_code'),
            'resolution_amount_minor' => $d->getAttribute('resolution_amount_minor'),
            'currency' => $d->getAttribute('currency'),
            'order_total_minor' => $order === null ? null : (int) $order->getAttribute('total_centimes'),
            'created_at' => $d->getAttribute('created_at')?->toIso8601String(),
            'resolved_at' => $d->getAttribute('resolved_at')?->toIso8601String(),
            // The lines the problem is about and what they cost (package
            // "After ordering"), and whether the automatic rules settled it.
            'items' => array_values((array) ($d->getAttribute('items') ?? [])),
            'claimed_minor' => $d->getAttribute('claimed_minor'),
            'auto_resolved_at' => $d->getAttribute('auto_resolved_at')?->toIso8601String(),
        ];

        if (! $forRestaurant) {
            // Why the automatic rules decided as they did, for support.
            $out['auto_decision'] = $d->getAttribute('auto_decision');
            // The customer's photos: fetched through the console's own,
            // audited route (GET admin/disputes/{d}/photos/{p}), no link.
            $out['photos'] = $d->photos()->get()->map(fn (DisputePhoto $p): array => [
                'id' => $p->public_id,
                'removed' => $p->path === null,
                'created_at' => $p->created_at->toIso8601String(),
            ])->values()->all();
        }

        if ($withEvents) {
            $out['events'] = DisputeEvent::where('dispute_id', $d->getKey())
                ->when($forRestaurant, fn ($q) => $q->where('internal', false))
                ->with('actor:id,name')->orderBy('occurred_at')->orderBy('id')->get()
                ->map(function (DisputeEvent $e) use ($forRestaurant): array {
                    $actor = $e->getRelationValue('actor')?->getAttribute('name');

                    return [
                        'action' => $e->getAttribute('action'),
                        'from_status' => $e->getAttribute('from_status'),
                        'to_status' => $e->getAttribute('to_status'),
                        'actor_party' => $e->getAttribute('actor_party'),
                        'actor' => $forRestaurant && $e->getAttribute('actor_party') === 'customer' && is_string($actor)
                            ? self::shortName($actor) : $actor,
                        'note' => $e->getAttribute('note'),
                        // Shown to administrators only; always false for the restaurant.
                        'internal' => (bool) $e->getAttribute('internal'),
                        'occurred_at' => $e->getAttribute('occurred_at')?->toIso8601String(),
                    ];
                })->values()->all();
        }

        return $out;
    }

    /** "Amani Kabila Mbuyi" becomes "Amani M." */
    public static function shortName(string $name): string
    {
        $parts = preg_split('/\s+/u', trim($name)) ?: [];

        if (count($parts) < 2) {
            return $parts[0] ?? '';
        }

        return $parts[0].' '.mb_strtoupper(mb_substr((string) end($parts), 0, 1)).'.';
    }
}
