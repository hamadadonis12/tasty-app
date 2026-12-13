<?php

declare(strict_types=1);

namespace App\Application\Settlements;

use App\Models\SettlementLine;
use App\Models\SettlementStatement;
use Carbon\CarbonImmutable;

/**
 * Which part of a statement happened before its period (QA S1).
 *
 * A statement settles everything not settled yet up to the end of its
 * period, not only what happened inside it: an order delivered late for an
 * earlier week, or every order since a restaurant started when no
 * statement was made before, is picked up by the next statement rather than
 * never paid (SettlementGenerator). That is on purpose - money owed must
 * not be lost - but it made "29 Nov - 6 Dec, 505 orders" look like a week's
 * trade when 412 of them were from November. So every statement says how
 * many of its orders (or a driver's trips) are from before its period, what
 * they come to, and from when, and the screens and documents show it.
 */
final class StatementCoverage
{
    /** Lines that are trade (not adjustments or cash). */
    public const TRADE = ['order', 'delivery', 'tip'];

    /**
     * @param  iterable<SettlementStatement>  $statements
     * @return array<int, array{line_count: int, gross_minor: int, earliest_at: string}> by statement id; none for a statement with nothing from before
     */
    public static function earlier(iterable $statements): array
    {
        $starts = [];
        foreach ($statements as $statement) {
            $start = $statement->getAttribute('period_start');
            if ($start !== null) {
                $starts[(int) $statement->getKey()] = $start;
            }
        }

        if ($starts === []) {
            return [];
        }

        $rows = SettlementLine::query()
            ->join('settlement_statements', 'settlement_statements.id', '=', 'settlement_lines.settlement_statement_id')
            ->whereIn('settlement_lines.settlement_statement_id', array_keys($starts))
            ->whereIn('settlement_lines.kind', self::TRADE)
            ->whereColumn('settlement_lines.occurred_at', '<', 'settlement_statements.period_start')
            ->groupBy('settlement_lines.settlement_statement_id')
            ->selectRaw('settlement_lines.settlement_statement_id as statement_id, count(*) as n, coalesce(sum(settlement_lines.gross_minor), 0) as gross, min(settlement_lines.occurred_at) as earliest')
            ->toBase()->get();

        $out = [];
        foreach ($rows as $row) {
            $out[(int) $row->statement_id] = [
                'line_count' => (int) $row->n,
                'gross_minor' => (int) $row->gross,
                'earliest_at' => CarbonImmutable::parse((string) $row->earliest, 'UTC')->toIso8601String(),
            ];
        }

        return $out;
    }

    /** @return array{line_count: int, gross_minor: int, earliest_at: string}|null */
    public static function earlierFor(SettlementStatement $statement): ?array
    {
        return self::earlier([$statement])[(int) $statement->getKey()] ?? null;
    }
}
