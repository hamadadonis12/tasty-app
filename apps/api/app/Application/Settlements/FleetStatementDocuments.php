<?php

declare(strict_types=1);

namespace App\Application\Settlements;

use App\Models\SettlementLine;
use App\Models\SettlementStatement;
use App\Support\Csv;
use App\Support\Pdf\SimplePdf;

/**
 * A delivery company's week as one CSV or PDF (logistics portal redesign):
 * its drivers' statements of that week, one row per driver, with the
 * deliveries, the fees earned, the refunds charged and what the company gets.
 * Same rules as StatementDocuments: minor units in the CSV with the currency
 * in its own column; major units with the currency beside every figure in
 * the PDF.
 */
final class FleetStatementDocuments
{
    /** @param  list<SettlementStatement>  $statements */
    public function csv(string $company, string $week, array $statements): string
    {
        $out = fopen('php://temp', 'r+');
        assert($out !== false);

        Csv::row($out, ['company', 'week', 'statement', 'driver', 'deliveries', 'fees_minor', 'refunds_minor', 'cash_held_minor', 'net_minor', 'currency', 'status']);
        foreach ($statements as $s) {
            Csv::row($out, [
                $company,
                $week,
                $s->getAttribute('number'),
                $s->driver?->user?->name,
                $this->deliveries($s),
                $s->getAttribute('gross_minor'),
                min(0, (int) $s->getAttribute('adjustments_minor')),
                $s->getAttribute('cash_held_minor'),
                $s->getAttribute('net_minor'),
                $s->getAttribute('currency'),
                $s->getAttribute('status'),
            ]);
        }

        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return $csv;
    }

    /** @param  list<SettlementStatement>  $statements */
    public function pdf(string $company, string $week, array $statements): string
    {
        $currency = (string) ($statements[0]?->getAttribute('currency') ?? 'CDF');
        $money = fn (int $minor): string => number_format($minor / 100, 2, '.', ' ').' '.$currency;

        $pdf = (new SimplePdf)
            ->line('TastyLife', 18, true)
            ->line(__('Weekly statement'), 13, true)
            ->gap()
            ->line($company, 11, true)
            ->line(__('Statement for the week of :week', ['week' => $week]))
            ->gap(14)
            ->row([0 => __('Driver'), 170 => __('Deliveries'), 240 => __('Fees earned'), 340 => __('Refunds'), 430 => __('You get')], 9, true);

        $fees = 0;
        $refunds = 0;
        $net = 0;
        $deliveries = 0;
        foreach ($statements as $s) {
            $count = $this->deliveries($s);
            $refund = min(0, (int) $s->getAttribute('adjustments_minor'));
            $pdf->row([
                0 => (string) ($s->driver?->user?->name ?? $s->getAttribute('number')),
                170 => (string) $count,
                240 => $money((int) $s->getAttribute('gross_minor')),
                340 => $money($refund),
                430 => $money((int) $s->getAttribute('net_minor')),
            ]);
            $fees += (int) $s->getAttribute('gross_minor');
            $refunds += $refund;
            $net += (int) $s->getAttribute('net_minor');
            $deliveries += $count;
        }

        $pdf->gap()->row([0 => __('Total'), 170 => (string) $deliveries, 240 => $money($fees), 340 => $money($refunds), 430 => $money($net)], 9, true);

        return $pdf->render();
    }

    private function deliveries(SettlementStatement $s): int
    {
        return SettlementLine::query()->where('settlement_statement_id', $s->id)->where('kind', 'delivery')->count();
    }
}
