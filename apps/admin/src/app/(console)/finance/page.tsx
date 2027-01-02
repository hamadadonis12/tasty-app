import { currencyName } from "@/lib/format";
import Link from "next/link";

import { ActionForm, Choice, Field } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
import { Card, Empty, Pill, StatStrip, Table } from "@/components/ui";
import { ApiError, api, apiPage, money, shortDateTime } from "@/lib/api";
import { shortDate } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import { StatementStatus } from "@/components/statement-status";
import {
  addAdjustment,
  addCommissionRule,
  generateStatements,
  runReconciliation,
} from "@/lib/operations-actions";
import type { Adjustment, City, DriverOverCashLimit, ReconciliationReport, Statement } from "@/lib/operations-types";
import { ActionLink, PageHeader, ViewTabs } from "@/components/page";

export const dynamic = "force-dynamic";

/**
 * Money owed to restaurants and drivers (audits G-110, G-123): settlement
 * statements, corrections, commission rules and the daily reconciliation.
 * Records only - payment happens outside TastyLife and is marked here.
 */
export default async function FinancePage({ searchParams }: { searchParams: Promise<{ status?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const status = (await searchParams).status === "paid" ? "paid" : (await searchParams).status === "issued" ? "issued" : undefined;

  let statements: Statement[];
  let statementMeta: Record<string, unknown> = {};
  let adjustments: Adjustment[];
  let reports: ReconciliationReport[];
  let cities: City[];
  let restaurants: { id: string; name: string }[];

  try {
    [{ items: statements, meta: statementMeta }, { items: adjustments }, { items: reports }, cities, { items: restaurants }] = await Promise.all([
      apiPage<Statement>(`/admin/statements${status ? `?status=${status}` : ""}`),
      apiPage<Adjustment>("/admin/adjustments"),
      apiPage<ReconciliationReport>("/admin/reconciliation"),
      api<City[]>("/admin/cities"),
      apiPage<{ id: string; name: string }>("/admin/restaurants?per_page=100"),
    ]);
  } catch (error) {
    return <LoadFailure what={t("ops.finance")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  // Drivers over their city's cash limit (enterprise gaps B2). Read on its
  // own: an API without it, or a refusal, leaves the rest of the page.
  let overLimit: DriverOverCashLimit[] | null = null;
  try {
    overLimit = await api<DriverOverCashLimit[]>("/admin/drivers/cash-limits");
  } catch {
    overLimit = null;
  }

  // Live restaurants with no commission rule in force earn TastyLife
  // nothing (QA S2). Read on its own, like the cash limits.
  let noCommission: { id: string; name: string }[] | null = null;
  try {
    noCommission = (await apiPage<{ id: string; name: string }>("/admin/restaurants?missing_commission=1&per_page=100")).items;
  } catch {
    noCommission = null;
  }

  const cityOptions = cities.map((c) => ({ value: c.id, label: c.name }));
  const currencies = [...new Set(cities.map((c) => c.currency)).add("CDF").add("USD")].map((c) => ({ value: c, label: currencyName(c) }));

  // What is still owed, per currency: francs and dollars are never added.
  // What TastyLife pays out and what parties owe it (a restaurant's cash
  // pickups, review F1) are kept apart rather than netted.
  // The API totals every issued statement, not just this page (PR #50
  // review 4); an older API without them is totalled from the page.
  const owed = new Map<string, number>();
  const owedToUs = new Map<string, number>();
  const apiTotals = (key: string) => statementMeta[key] as { currency: string; net_minor: number }[] | undefined;
  if (Array.isArray(apiTotals("owed_by_currency")) && Array.isArray(apiTotals("receivable_by_currency"))) {
    for (const row of apiTotals("owed_by_currency") ?? []) owed.set(row.currency, row.net_minor);
    for (const row of apiTotals("receivable_by_currency") ?? []) owedToUs.set(row.currency, row.net_minor);
  } else {
    for (const s of statements.filter((s) => s.status === "issued")) {
      if (s.net_minor >= 0) owed.set(s.currency, (owed.get(s.currency) ?? 0) + s.net_minor);
      else owedToUs.set(s.currency, (owedToUs.get(s.currency) ?? 0) - s.net_minor);
    }
  }

  return (
    <>
      <PageHeader
        title={t("ops.finance")}
        description={t("desc.finance")}
        actions={
          <>
            <ActionLink href="/finance/overview">{t("nav.financeOverview")}</ActionLink>
            <ActionLink href="/refunds">{t("nav.refunds")}</ActionLink>
          </>
        }
      />

      <StatStrip
        label={t("ops.finance")}
        items={[
          {
            label: t("ops.stillOwed").replace(/:\s*$/, ""),
            value: owed.size ? [...owed.entries()].map(([currency, net]) => money(net, currency)).join(" + ") : "0",
            href: "/finance?status=issued",
          },
          {
            label: t("ops.owedByParties").replace(/:\s*$/, ""),
            value: owedToUs.size ? [...owedToUs.entries()].map(([currency, amount]) => money(amount, currency)).join(" + ") : "0",
            tone: owedToUs.size ? "warn" : undefined,
          },
          ...(overLimit === null
            ? []
            : [
                {
                  label: t("finance.cashLimit"),
                  value: String(overLimit.filter((d) => d.level === "over").length),
                  tone: overLimit.some((d) => d.level === "over") ? ("bad" as const) : undefined,
                },
              ]),
          {
            label: t("ops.commission"),
            value: noCommission === null ? "—" : String(noCommission.length),
            tone: noCommission?.length ? "warn" : undefined,
          },
        ]}
      />

      <Card
        title={t("ops.statements")}
        action={
          <ViewTabs
            label={t("ops.statements")}
            items={[
              { href: "/finance", label: t("ops.all"), current: status === undefined },
              { href: "/finance?status=issued", label: t("ops.unpaid"), current: status === "issued" },
              { href: "/finance?status=paid", label: t("ops.paid"), current: status === "paid" },
            ]}
          />
        }
      >
        {owed.size > 0 && (
          <p className="mb-3 text-sm">
            {t("ops.stillOwed")}{" "}
            {[...owed.entries()].map(([currency, net]) => (
              <span key={currency} className="mr-3 font-semibold tabular-nums">{money(net, currency)}</span>
            ))}
          </p>
        )}
        {owedToUs.size > 0 && (
          <p className="mb-3 text-sm">
            {t("ops.owedByParties")}{" "}
            {[...owedToUs.entries()].map(([currency, amount]) => (
              <span key={currency} className="mr-3 font-semibold tabular-nums">{money(amount, currency)}</span>
            ))}
          </p>
        )}
        {statements.length === 0 ? (
          <Empty title={t("ops.noStatements")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("ops.statement")}</th>
                <th className="py-2 pr-3">{t("ops.party")}</th>
                <th className="py-2 pr-3">{t("ops.period")}</th>
                <th className="py-2 pr-3">{t("ops.net")}</th>
                <th className="py-2 pr-3">{t("ops.status")}</th>
              </tr>
            }
          >
            {statements.map((s) => (
              <tr key={s.id}>
                <td className="py-2 pr-3"><Link className="underline" href={`/finance/${s.id}`}>{s.number}</Link></td>
                <td className="py-2 pr-3">{s.party_name} <span className="text-xs text-black/55">{t(s.party_type === "restaurant" ? "ops.restaurant" : "ops.driver")}</span></td>
                <td className="py-2 pr-3">
                  {shortDate(s.period_start, locale)} — {shortDate(s.period_end, locale)}
                  {/* Older orders settled here too (QA S1). */}
                  {s.earlier && (
                    <span className="block text-xs text-black/65">
                      {t("ops.statementEarlierShort", { count: s.earlier.line_count, date: shortDate(s.earlier.earliest_at, locale) })}
                    </span>
                  )}
                </td>
                <td className="py-2 pr-3 tabular-nums">
                  {s.net_minor < 0 ? `${t("ops.owedToTastyLife")} ${money(-s.net_minor, s.currency)}` : money(s.net_minor, s.currency)}
                </td>
                <td className="py-2 pr-3"><StatementStatus status={s.status} t={t} /></td>
              </tr>
            ))}
          </Table>
        )}
        <div className="mt-4">
          <p className="mb-1 text-xs text-black/65">{t("ops.generateNote")}</p>
          <ActionForm action={generateStatements} submitLabel={t("ops.generate")}>
            <Choice label={t("ops.city")} name="city" options={cityOptions} />
            <Field label={t("ops.from")} name="from" type="date" required />
            <Field label={t("ops.toExclusive")} name="to" type="date" required />
          </ActionForm>
        </div>
      </Card>

      {overLimit !== null && (
        <Card title={t("finance.cashLimit")}>
          <p className="mb-2 text-xs text-black/65">{t("finance.cashLimit.note")}</p>
          {overLimit.length === 0 ? (
            <Empty title={t("finance.cashLimit.none")} />
          ) : (
            <Table
              head={
                <tr>
                  <th className="py-2 pr-3">{t("ops.driver")}</th>
                  <th className="py-2 pr-3">{t("finance.cashLimit.held")}</th>
                  <th className="py-2 pr-3">{t("finance.cashLimit.limit")}</th>
                  <th className="py-2 pr-3">{t("finance.cashLimit.toHandIn")}</th>
                  <th className="py-2 pr-3">{t("finance.cashLimit.lastHandIn")}</th>
                </tr>
              }
            >
              {overLimit.map((d) => (
                <tr key={d.driver_id ?? d.name ?? ""}>
                  <td className="py-2 pr-3">
                    {d.driver_id ? <Link className="underline" href={`/drivers/${d.driver_id}`}>{d.name ?? "—"}</Link> : d.name ?? "—"}{" "}
                    {d.level === "over" ? <Pill tone="bad">{t("finance.cashLimit.over")}</Pill> : <Pill tone="warn">{t("finance.cashLimit.warning")}</Pill>}
                  </td>
                  <td className="py-2 pr-3 tabular-nums">{money(d.held_minor, d.currency)}</td>
                  <td className="py-2 pr-3 tabular-nums">{d.limit_minor === null ? "—" : money(d.limit_minor, d.currency)}</td>
                  <td className="py-2 pr-3 tabular-nums">{money(d.to_hand_in_minor, d.currency)}</td>
                  <td className="py-2 pr-3">{d.last_hand_in_at ? shortDateTime(d.last_hand_in_at, locale) : t("finance.cashLimit.never")}</td>
                </tr>
              ))}
            </Table>
          )}
        </Card>
      )}

      <div className="grid gap-4 lg:grid-cols-2" id="commission">
        <Card title={t("ops.commission")}>
          {noCommission !== null && noCommission.length > 0 && (
            <div className="mb-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-900" role="alert" data-testid="no-commission">
              <p className="font-medium">{t("finance.noCommission", { count: noCommission.length })}</p>
              <p className="text-xs">{noCommission.map((r) => r.name).join(", ")}</p>
            </div>
          )}
          <p className="mb-2 text-xs text-black/65">{t("ops.commissionNote")}</p>
          <ActionForm action={addCommissionRule} submitLabel={t("ops.add")}>
            <Choice label={t("ops.restaurant")} name="restaurant" options={restaurants.map((r) => ({ value: r.id, label: r.name }))} />
            <Field label={t("ops.percent")} name="percent" required defaultValue="15" />
            <Field label={t("ops.fixedPerOrder")} name="fixed" defaultValue="0" />
            <Choice label={t("ops.currency")} name="currency" options={currencies} defaultValue="CDF" />
            <Field label={t("ops.from")} name="effective_from" type="date" required />
            <Field label={t("ops.note")} name="note" />
          </ActionForm>
        </Card>

        <Card title={t("ops.adjustments")}>
          <ActionForm action={addAdjustment} submitLabel={t("ops.add")}>
            <Choice label={t("ops.party")} name="party_type" options={[{ value: "restaurant", label: t("ops.restaurant") }, { value: "driver", label: t("ops.driver") }]} />
            <Field label={t("ops.partyId")} name="party_id" required />
            <Field label={t("ops.amountSigned")} name="amount" required />
            <Choice label={t("ops.currency")} name="currency" options={currencies} defaultValue="CDF" />
            <Choice
              label={t("ops.why")}
              name="reason_code"
              options={(["correction", "bonus", "penalty", "equipment", "other"] as const).map((c) => ({ value: c, label: t(`ops.adjustment.${c}`) }))}
            />
            <Field label={t("ops.note")} name="note" required />
          </ActionForm>
          <ul className="mt-3 space-y-1 text-sm">
            {adjustments.slice(0, 10).map((a) => (
              <li key={a.id}>
                <span className="tabular-nums">{money(a.amount_minor, a.currency)}</span> · {a.party_name} · {a.note}
                <span className="text-xs text-black/55"> {a.statement_number ?? t("ops.waitingForStatement")}</span>
              </li>
            ))}
          </ul>
        </Card>
      </div>

      <Card title={t("ops.reconciliation")}>
        <ActionForm action={runReconciliation} submitLabel={t("ops.runNow")}>
          <Choice label={t("ops.city")} name="city" options={cityOptions} />
          <Field label={t("ops.day")} name="date" type="date" required />
        </ActionForm>
        {reports.length === 0 ? (
          <Empty title={t("ops.noReports")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("ops.day")}</th>
                <th className="py-2 pr-3">{t("ops.city")}</th>
                <th className="py-2 pr-3">{t("ops.ordersChecked")}</th>
                <th className="py-2 pr-3">{t("ops.mismatches")}</th>
              </tr>
            }
          >
            {reports.map((r) => (
              <tr key={r.id}>
                <td className="py-2 pr-3"><Link className="underline" href={`/finance/reconciliation/${r.id}`}>{r.business_date}</Link></td>
                <td className="py-2 pr-3">{r.city}</td>
                <td className="py-2 pr-3 tabular-nums">{r.orders_checked}</td>
                <td className="py-2 pr-3">{r.mismatch_count === 0 ? <Pill tone="good">0</Pill> : <Pill tone="bad">{r.mismatch_count}</Pill>}</td>
              </tr>
            ))}
          </Table>
        )}
      </Card>
    </>
  );
}
