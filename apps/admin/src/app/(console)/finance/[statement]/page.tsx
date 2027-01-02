import { currencyName } from "@/lib/format";
import { ActionForm, Field } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
import { Card, Stat, StatRow, Table } from "@/components/ui";
import { ApiError, api, money, shortDateTime } from "@/lib/api";
import { shortDate } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import { markStatementPaid } from "@/lib/operations-actions";
import type { Statement } from "@/lib/operations-types";
import { StatementStatus } from "@/components/statement-status";
import { PageHeader } from "@/components/page";

export const dynamic = "force-dynamic";

/** One settlement statement: its lines, downloads, and "mark as paid" (audit G-110). */
export default async function StatementPage({ params }: { params: Promise<{ statement: string }> }) {
  const { statement: id } = await params;
  const t = await getT();
  const locale = await getLocale();
  let s: Statement;

  try {
    s = await api<Statement>(`/admin/statements/${id}`);
  } catch (error) {
    return <LoadFailure what={t("ops.statement")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  // A negative net: the party holds more cash than it is owed and owes
  // TastyLife the difference (review F1, F4).
  const owed = s.net_minor < 0;

  return (
    <>
      <PageHeader
        title={<>{t("ops.statement")} {s.number}</>}
        breadcrumbs={[{ label: t("ops.finance"), href: "/finance" }]}
        badges={<StatementStatus status={s.status} t={t} />}
        description={
          <>
            {s.party_name} · {shortDate(s.period_start, locale)} — {shortDate(s.period_end, locale)} · {currencyName(s.currency)}
            {/* Everything not settled before is settled here, so say what is older (QA S1). */}
            {s.earlier && (
              <span className="block font-medium" data-testid="statement-earlier">
                {t("ops.statementEarlier", {
                  count: s.earlier.line_count,
                  date: shortDate(s.earlier.earliest_at, locale),
                  amount: money(s.earlier.gross_minor, s.currency),
                })}
              </span>
            )}
            {/* Where the driver's pay goes, masked (tracker G-121). */}
            {s.party_type === "driver" && (
              <span className="block">{s.payout_destination ? t("payout.statementTo", { label: s.payout_destination }) : t("payout.statementNoAccount")}</span>
            )}
          </>
        }
      />

      <StatRow>
        <Stat label={t("ops.gross")} value={money(s.gross_minor, s.currency)} />
        <Stat label={t("ops.commission")} value={money(-s.commission_minor, s.currency)} />
        <Stat label={t("ops.adjustments")} value={money(s.adjustments_minor, s.currency)} />
        {(s.cash_held_minor ?? 0) !== 0 && <Stat label={t("ops.cashHeld")} value={money(-(s.cash_held_minor ?? 0), s.currency)} />}
        {owed ? (
          <Stat label={t("ops.owedToTastyLife")} value={money(-s.net_minor, s.currency)} />
        ) : (
          <Stat label={t("ops.net")} value={money(s.net_minor, s.currency)} />
        )}
      </StatRow>

      <Card
        title={t("ops.lines")}
        action={
          <span className="flex gap-3 text-sm">
            <a className="underline" href={`/statements/${s.id}/pdf`}>{t("ops.downloadPdf")}</a>
            <a className="underline" href={`/statements/${s.id}/csv`}>{t("ops.downloadCsv")}</a>
          </span>
        }
      >
        <Table
          head={
            <tr>
              <th className="py-2 pr-3">{t("ops.reference")}</th>
              <th className="py-2 pr-3">{t("ops.when")}</th>
              <th className="py-2 pr-3">{t("ops.gross")}</th>
              <th className="py-2 pr-3">{t("ops.commission")}</th>
              <th className="py-2 pr-3">{t("ops.net")}</th>
            </tr>
          }
        >
          {(s.lines ?? []).map((l, i) => (
            <tr key={`${l.reference}-${i}`}>
              <td className="py-2 pr-3">
                {l.kind === "adjustment" && l.reference.startsWith("carried_forward ")
                  ? t("ops.carriedFromLine", { number: l.reference.slice("carried_forward ".length) })
                  : l.kind === "adjustment"
                    ? t("ops.adjustmentLine", { reason: l.reference })
                    : l.kind === "cash"
                      ? t("ops.cashLine")
                      : l.reference}
                {l.before_period && <span className="text-xs text-black/60"> · {t("ops.beforePeriod")}</span>}
                {l.kind === "order" && (l.cash_held_minor ?? 0) > 0 && (
                  <span className="text-xs text-black/60"> · {t("ops.cashHeld")} {money(l.cash_held_minor ?? 0, s.currency)}</span>
                )}
              </td>
              <td className="py-2 pr-3">{shortDateTime(l.occurred_at, locale)}</td>
              <td className="py-2 pr-3 tabular-nums">{money(l.gross_minor, s.currency)}</td>
              <td className="py-2 pr-3 tabular-nums">{money(-l.commission_minor, s.currency)}</td>
              <td className="py-2 pr-3 tabular-nums">{money(l.net_minor, s.currency)}</td>
            </tr>
          ))}
        </Table>
      </Card>

      <Card title={t("ops.payment")}>
        {s.status === "paid" ? (
          <p className="text-sm">{t("ops.paidOn", { date: shortDateTime(s.paid_at, locale), reference: s.payment_reference ?? "—" })}</p>
        ) : s.status === "carried_forward" ? (
          <p className="text-sm">{t("ops.carriedForwardNote")}</p>
        ) : (
          <>
            <p className="mb-2 text-xs text-black/65">{t(owed ? "ops.owedNote" : "ops.markPaidNote")}</p>
            <ActionForm action={markStatementPaid} submitLabel={t("ops.markPaid")}>
              <input type="hidden" name="statement" value={s.id} />
              <Field label={t("ops.paymentReference")} name="payment_reference" required />
              <Field label={t("ops.note")} name="note" />
            </ActionForm>
          </>
        )}
      </Card>
    </>
  );
}
