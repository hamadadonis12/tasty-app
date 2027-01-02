import { currencyName } from "@/lib/format";
import Link from "next/link";

import { LoadFailure } from "@/components/load-failure";
import { Card, Empty, Table } from "@/components/ui";
import { ApiError, api, money } from "@/lib/api";
import { getT } from "@/lib/i18n/server";
import type { ReconciliationReport } from "@/lib/operations-types";
import { PageHeader } from "@/components/page";

export const dynamic = "force-dynamic";

const CODES = [
  "not_paid",
  "payment_amount_differs",
  "payment_currency_differs",
  "cash_amount_differs",
  "paid_twice",
  "cancelled_but_paid",
  "settled_amount_differs",
  "missing_from_statement",
] as const;

/** One day's reconciliation: totals per currency and every mismatch (audit G-123). */
export default async function ReconciliationPage({ params }: { params: Promise<{ report: string }> }) {
  const { report: id } = await params;
  const t = await getT();
  let r: ReconciliationReport;

  try {
    r = await api<ReconciliationReport>(`/admin/reconciliation/${id}`);
  } catch (error) {
    return <LoadFailure what={t("ops.reconciliation")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const label = (code: string) => ((CODES as readonly string[]).includes(code) ? t(`ops.mismatch.${code as (typeof CODES)[number]}`) : code);

  return (
    <>
      <PageHeader title={t("ops.reconciliationFor", { date: r.business_date, city: r.city ?? "" })} description={t("desc.finance.reconciliation.report")} />

      <Card title={t("ops.totals")}>
        <Table
          head={
            <tr>
              <th className="py-2 pr-3">{t("ops.currency")}</th>
              <th className="py-2 pr-3">{t("ops.delivered")}</th>
              <th className="py-2 pr-3">{t("ops.paymentsRecorded")}</th>
              <th className="py-2 pr-3">{t("ops.cashCollected")}</th>
              <th className="py-2 pr-3">{t("ops.settled")}</th>
            </tr>
          }
        >
          {Object.entries(r.totals).map(([currency, row]) => (
            <tr key={currency}>
              <td className="py-2 pr-3">{currencyName(currency)}</td>
              <td className="py-2 pr-3 tabular-nums">{row.orders_delivered} · {money(row.delivered_total_minor, currency)}</td>
              <td className="py-2 pr-3 tabular-nums">{money(row.payments_recorded_minor, currency)}</td>
              <td className="py-2 pr-3 tabular-nums">{money(row.cash_collected_minor, currency)}</td>
              <td className="py-2 pr-3 tabular-nums">{money(row.settled_gross_minor, currency)}</td>
            </tr>
          ))}
        </Table>
      </Card>

      <Card title={t("ops.mismatches")}>
        {(r.mismatches ?? []).length === 0 ? (
          <Empty title={t("ops.allAgree")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("ops.order")}</th>
                <th className="py-2 pr-3">{t("ops.problem")}</th>
                <th className="py-2 pr-3">{t("ops.expected")}</th>
                <th className="py-2 pr-3">{t("ops.found")}</th>
              </tr>
            }
          >
            {(r.mismatches ?? []).map((m, i) => (
              <tr key={`${m.order_id}-${i}`}>
                <td className="py-2 pr-3">
                  {m.order_id ? <Link className="underline" href={`/orders/${m.order_id}`}>{m.order_reference}</Link> : "—"}
                  <span className="block text-xs text-black/55">{m.restaurant}</span>
                </td>
                <td className="py-2 pr-3">{label(m.code)}</td>
                <td className="py-2 pr-3 tabular-nums">{m.expected_minor === null ? "—" : money(m.expected_minor, m.currency)}</td>
                <td className="py-2 pr-3 tabular-nums">{m.actual_minor === null ? "—" : money(m.actual_minor, m.currency)}</td>
              </tr>
            ))}
          </Table>
        )}
      </Card>
    </>
  );
}
