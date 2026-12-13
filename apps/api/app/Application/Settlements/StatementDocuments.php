<?php

declare(strict_types=1);

namespace App\Application\Settlements;

use App\Application\Cities\CityDirectory;
use App\Models\SettlementLine;
use App\Models\SettlementStatement;
use App\Support\Csv;
use App\Support\Pdf\SimplePdf;
use Carbon\CarbonImmutable;

/**
 * A settlement statement as a CSV or a PDF to download (audit G-110).
 *
 * Amounts in the CSV are minor units with their currency in its own column,
 * so a spreadsheet never mistakes francs for dollars. The PDF is for people:
 * amounts in major units with the currency code beside every figure. Words are
 * in the language of the request.
 */
final class StatementDocuments
{
    public function csv(SettlementStatement $statement): string
    {
        $out = fopen('php://temp', 'r+');
        assert($out !== false);

        Csv::row($out, ['statement', 'party', 'currency', 'period_start', 'period_end', 'status']);
        Csv::row($out, [
            $statement->getAttribute('number'),
            $this->partyName($statement),
            $statement->getAttribute('currency'),
            $statement->getAttribute('period_start')?->toIso8601String(),
            $statement->getAttribute('period_end')?->toIso8601String(),
            $statement->getAttribute('status'),
        ]);
        Csv::row($out, []);
        // before_period: an order (or trip) from before the period, settled
        // now because no earlier statement had it (QA S1).
        Csv::row($out, ['kind', 'reference', 'occurred_at', 'gross_minor', 'commission_minor', 'adjustment_minor', 'cash_held_minor', 'offer_minor', 'net_minor', 'currency', 'before_period']);

        $start = $statement->getAttribute('period_start');
        foreach ($this->lines($statement) as $line) {
            Csv::row($out, [
                $line->getAttribute('kind'),
                $line->getAttribute('reference'),
                $line->getAttribute('occurred_at')?->toIso8601String(),
                $line->getAttribute('gross_minor'),
                $line->getAttribute('commission_minor'),
                $line->getAttribute('adjustment_minor'),
                $line->getAttribute('cash_held_minor'),
                (int) $line->getAttribute('offer_minor'),
                $line->getAttribute('net_minor'),
                $statement->getAttribute('currency'),
                $this->beforePeriod($line, $start) ? 'yes' : 'no',
            ]);
        }

        Csv::row($out, []);
        Csv::row($out, ['total', '', '', $statement->getAttribute('gross_minor'), $statement->getAttribute('commission_minor'),
            $statement->getAttribute('adjustments_minor'), $statement->getAttribute('cash_held_minor'), (int) $statement->getAttribute('offers_minor'), $statement->getAttribute('net_minor'), $statement->getAttribute('currency')]);

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    public function pdf(SettlementStatement $statement): string
    {
        $currency = (string) $statement->getAttribute('currency');
        $money = fn (int $minor): string => number_format($minor / 100, 2, '.', ' ').' '.$currency;
        $tz = (string) ($statement->getRelationValue('city')?->getAttribute('timezone') ?? app(CityDirectory::class)->timezone(null));

        $pdf = (new SimplePdf)
            ->line('TastyLife', 18, true)
            ->line(__('Settlement statement :number', ['number' => (string) $statement->getAttribute('number')]), 13, true)
            ->gap()
            ->line($this->partyName($statement), 11, true)
            ->line(__('Period: :from to :to', [
                'from' => $statement->getAttribute('period_start')?->setTimezone($tz)->format('Y-m-d'),
                'to' => $statement->getAttribute('period_end')?->setTimezone($tz)->subSecond()->format('Y-m-d'),
            ]))
            ->line($this->coverage($statement, $tz))
            ->line(__('Status: :status', ['status' => match ($statement->getAttribute('status')) {
                'paid' => __('Paid'),
                // Owed to TastyLife, taken off the next statement (PR #50 review 4).
                'carried_forward' => __('Carried to the next statement'),
                default => __('Awaiting payment'),
            }]))
            ->gap()
            ->row([0 => __('Gross sales'), 300 => $money((int) $statement->getAttribute('gross_minor'))], 10)
            ->row([0 => __('Commission'), 300 => $money(-(int) $statement->getAttribute('commission_minor'))], 10)
            ->row([0 => __('Adjustments'), 300 => $money((int) $statement->getAttribute('adjustments_minor'))], 10)
            // Cash the party already took from customers (review F1, F4).
            ->row([0 => __('Cash already held'), 300 => $money(-(int) $statement->getAttribute('cash_held_minor'))], 10)
            // Offers the restaurant ran and paid for (restaurant portal, "Offers").
            ->row([0 => __('Offers you paid for'), 300 => $money(-(int) $statement->getAttribute('offers_minor'))], 10)
            // A negative net is owed to TastyLife, and says so.
            ->row((int) $statement->getAttribute('net_minor') < 0
                ? [0 => __('Owed to TastyLife'), 300 => $money(-(int) $statement->getAttribute('net_minor'))]
                : [0 => __('Net payable'), 300 => $money((int) $statement->getAttribute('net_minor'))], 11, true)
            ->gap(14)
            ->row([0 => __('Reference'), 110 => __('Date'), 210 => __('Gross'), 300 => __('Commission'), 400 => __('Net')], 9, true);

        foreach ($this->lines($statement) as $line) {
            $pdf->row([
                0 => (string) $line->getAttribute('reference'),
                110 => (string) $line->getAttribute('occurred_at')?->setTimezone($tz)->format('Y-m-d'),
                210 => match ($line->getAttribute('kind')) {
                    'adjustment' => __('Adjustment'),
                    'cash' => __('Cash already held'),
                    default => $money((int) $line->getAttribute('gross_minor')),
                },
                300 => $money(-(int) $line->getAttribute('commission_minor')),
                400 => $money((int) $line->getAttribute('net_minor')),
            ]);
        }

        if ($statement->getAttribute('status') === 'paid') {
            $pdf->gap(14)->line(__('Marked paid on :date. Reference: :reference', [
                'date' => $statement->getAttribute('paid_at')?->setTimezone($tz)->format('Y-m-d'),
                'reference' => (string) ($statement->getAttribute('payment_reference') ?? '—'),
            ]));
        }

        return $pdf->render();
    }

    /**
     * What the statement holds besides its period (QA S1): "Includes 412
     * orders from before this period (from 2026-11-05): 41 000 000.00 CDF",
     * or that everything is from the period.
     */
    private function coverage(SettlementStatement $statement, string $tz): string
    {
        $earlier = StatementCoverage::earlierFor($statement);

        if ($earlier === null) {
            return __('Everything on this statement is from this period.');
        }

        return __('Includes :count from before this period (from :date) that no earlier statement had: :amount', [
            'count' => $statement->getAttribute('party_type') === 'restaurant'
                ? trans_choice(':count order|:count orders', $earlier['line_count'])
                : trans_choice(':count delivery|:count deliveries', $earlier['line_count']),
            'date' => CarbonImmutable::parse($earlier['earliest_at'])->setTimezone($tz)->format('Y-m-d'),
            'amount' => number_format($earlier['gross_minor'] / 100, 2, '.', ' ').' '.$statement->getAttribute('currency'),
        ]);
    }

    private function beforePeriod(SettlementLine $line, mixed $start): bool
    {
        $at = $line->getAttribute('occurred_at');

        return in_array($line->getAttribute('kind'), StatementCoverage::TRADE, true)
            && $at instanceof \DateTimeInterface && $start instanceof \DateTimeInterface && $at < $start;
    }

    /** @return iterable<SettlementLine> */
    private function lines(SettlementStatement $statement): iterable
    {
        return SettlementLine::where('settlement_statement_id', $statement->getKey())
            ->orderBy('occurred_at')->orderBy('id')->get();
    }

    private function partyName(SettlementStatement $statement): string
    {
        if ($statement->getAttribute('party_type') === 'restaurant') {
            return (string) ($statement->getRelationValue('restaurant')?->getAttribute('name') ?? '');
        }

        $driver = $statement->getRelationValue('driver');

        return (string) ($driver?->getRelationValue('user')?->getAttribute('name') ?? __('Driver'));
    }
}
