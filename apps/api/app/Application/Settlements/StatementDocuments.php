<?php

declare(strict_types=1);

namespace App\Application\Settlements;

use App\Application\Cities\CityDirectory;
use App\Models\SettlementLine;
use App\Models\SettlementStatement;
use App\Support\Pdf\SimplePdf;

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

        fputcsv($out, ['statement', 'party', 'currency', 'period_start', 'period_end', 'status'], escape: '\\');
        fputcsv($out, [
            $statement->getAttribute('number'),
            $this->partyName($statement),
            $statement->getAttribute('currency'),
            $statement->getAttribute('period_start')?->toIso8601String(),
            $statement->getAttribute('period_end')?->toIso8601String(),
            $statement->getAttribute('status'),
        ], escape: '\\');
        fputcsv($out, [], escape: '\\');
        fputcsv($out, ['kind', 'reference', 'occurred_at', 'gross_minor', 'commission_minor', 'adjustment_minor', 'cash_held_minor', 'net_minor', 'currency'], escape: '\\');

        foreach ($this->lines($statement) as $line) {
            fputcsv($out, [
                $line->getAttribute('kind'),
                $line->getAttribute('reference'),
                $line->getAttribute('occurred_at')?->toIso8601String(),
                $line->getAttribute('gross_minor'),
                $line->getAttribute('commission_minor'),
                $line->getAttribute('adjustment_minor'),
                $line->getAttribute('cash_held_minor'),
                $line->getAttribute('net_minor'),
                $statement->getAttribute('currency'),
            ], escape: '\\');
        }

        fputcsv($out, [], escape: '\\');
        fputcsv($out, ['total', '', '', $statement->getAttribute('gross_minor'), $statement->getAttribute('commission_minor'),
            $statement->getAttribute('adjustments_minor'), $statement->getAttribute('cash_held_minor'), $statement->getAttribute('net_minor'), $statement->getAttribute('currency')], escape: '\\');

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
            ->line(__('Status: :status', ['status' => $statement->getAttribute('status') === 'paid' ? __('Paid') : __('Awaiting payment')]))
            ->gap()
            ->row([0 => __('Gross sales'), 300 => $money((int) $statement->getAttribute('gross_minor'))], 10)
            ->row([0 => __('Commission'), 300 => $money(-(int) $statement->getAttribute('commission_minor'))], 10)
            ->row([0 => __('Adjustments'), 300 => $money((int) $statement->getAttribute('adjustments_minor'))], 10)
            // Cash the party already took from customers (review F1, F4).
            ->row([0 => __('Cash already held'), 300 => $money(-(int) $statement->getAttribute('cash_held_minor'))], 10)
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
