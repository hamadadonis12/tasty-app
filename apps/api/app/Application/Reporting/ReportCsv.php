<?php

declare(strict_types=1);

namespace App\Application\Reporting;

use App\Support\Csv;

/**
 * The owner's sales report as one spreadsheet (restaurant portal, "Sales
 * reports").
 *
 * A section per table, each with a title row and plain headings in the
 * reader's language. Amounts are in the main unit (12500.00 francs, not
 * 1250000 centimes), so a spreadsheet adds them up as they are. Every cell
 * goes through App\Support\Csv, so a dish named "=SUM(...)" stays text.
 */
final class ReportCsv
{
    /** @param  array<string, mixed>  $report  the owner report (Owner\ReportController) */
    public static function render(array $report): string
    {
        $out = fopen('php://temp', 'r+');
        $money = fn (int $minor): string => number_format($minor / 100, 2, '.', '');
        $currency = (string) ($report['currency'] ?? 'CDF');
        $current = (array) ($report['current'] ?? []);
        $previous = (array) ($report['previous'] ?? []);

        Csv::row($out, [__('Sales report'), substr((string) $report['from'], 0, 10), substr((string) $report['to'], 0, 10), $currency]);
        Csv::row($out, []);

        Csv::row($out, [__('Summary'), __('This period'), __('Period before')]);
        foreach ([
            [__('Orders placed'), 'orders_placed', false],
            [__('Orders delivered'), 'orders_delivered', false],
            [__('Orders cancelled'), 'orders_cancelled', false],
            [__('Revenue'), 'revenue_centimes', true],
            [__('Average basket'), 'average_order_centimes', true],
            [__('Average stars'), 'average_rating', false],
        ] as [$label, $key, $isMoney]) {
            $now = $current[$key] ?? null;
            $before = $previous[$key] ?? null;
            Csv::row($out, [$label,
                $isMoney && $now !== null ? $money((int) $now) : $now,
                $isMoney && $before !== null ? $money((int) $before) : $before]);
        }

        Csv::row($out, []);
        Csv::row($out, [__('Day'), __('Orders placed'), __('Orders delivered'), __('Revenue')]);
        foreach ((array) ($report['daily'] ?? []) as $day) {
            Csv::row($out, [$day['date'], $day['orders'], $day['delivered'], $money((int) $day['revenue_centimes'])]);
        }

        Csv::row($out, []);
        Csv::row($out, [__('Best dishes'), __('Quantity sold'), __('Revenue')]);
        foreach ((array) ($report['best_dishes'] ?? []) as $dish) {
            Csv::row($out, [$dish['name'], $dish['quantity'], $money((int) $dish['revenue_centimes'])]);
        }

        Csv::row($out, []);
        Csv::row($out, [__('Branch'), __('Orders placed'), __('Revenue'), __('Currency')]);
        foreach ((array) ($report['by_branch'] ?? []) as $branch) {
            Csv::row($out, [$branch['branch'], $branch['orders'], $money((int) $branch['revenue_centimes']), $branch['currency']]);
        }

        Csv::row($out, []);
        Csv::row($out, [__('Cancellation reason'), __('Orders')]);
        foreach ((array) ($report['cancellations'] ?? []) as $row) {
            Csv::row($out, [$row['reason'], $row['count']]);
        }

        Csv::row($out, []);
        Csv::row($out, [__('Week of'), __('Ratings'), __('Average stars')]);
        foreach ((array) ($report['ratings_trend'] ?? []) as $week) {
            Csv::row($out, [$week['week_of'], $week['ratings'], $week['average']]);
        }

        Csv::row($out, []);
        $days = [1 => __('Mon'), 2 => __('Tue'), 3 => __('Wed'), 4 => __('Thu'), 5 => __('Fri'), 6 => __('Sat'), 7 => __('Sun')];
        Csv::row($out, array_merge([__('Orders by hour')], array_map(fn (int $h): string => sprintf('%02d:00', $h), range(0, 23))));
        $grid = [];
        foreach ((array) ($report['busy_hours'] ?? []) as $cell) {
            $grid[(int) $cell['day']][(int) $cell['hour']] = (int) $cell['orders'];
        }
        foreach ($days as $number => $name) {
            Csv::row($out, array_merge([$name], array_map(fn (int $h): int => $grid[$number][$h] ?? 0, range(0, 23))));
        }

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        // A byte-order mark, so Excel opens accents (é, è) correctly.
        return "\u{FEFF}".$csv;
    }
}
