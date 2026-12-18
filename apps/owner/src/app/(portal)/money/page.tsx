import { ActionForm } from "@/components/action-form";
import { Card, Empty, ErrorPanel, PageHeader, Pill } from "@/components/ui";
import { StatementsTable, type StatementRow } from "@/components/statements-table";
import { ApiError, api, apiPage, money } from "@/lib/api";
import { commentOnDispute } from "@/lib/catalogue-actions";
import type { CommissionRule, Dispute, Statement } from "@/lib/catalogue-types";
import type { Report } from "@/lib/types";
import { shortDate } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import { ownedRestaurants, selectedBranch } from "@/lib/session";

export const dynamic = "force-dynamic";

const DISPUTE_TONE = { open: "warn", investigating: "info", resolved: "good", rejected: "neutral" } as const;

/**
 * What TastyLife owes the restaurant (audits G-110, G-123): weekly
 * settlement statements to download, the commission it is on, and its
 * disputes. Payments happen outside TastyLife; a statement shows when it was
 * marked paid and with what reference.
 */
export default async function MoneyPage() {
  const t = await getT();
  const locale = await getLocale();
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);
  const restaurant = restaurants.find((r) => r.branches.some((b) => b.id === branch.id)) ?? restaurants[0];

  let statements: Statement[];
  let commission: { current: CommissionRule | null; history: CommissionRule[] };
  let disputes: Dispute[];
  let weeks: Report | null;
  let thisWeek: Report | null;

  // Kinshasa dates: this week from Monday, and the eight weeks before it.
  const iso = (d: Date) => new Intl.DateTimeFormat("en-CA", { timeZone: "Africa/Kinshasa" }).format(d);
  const today = new Date(`${iso(new Date())}T12:00:00Z`);
  const monday = new Date(today.getTime() - ((today.getUTCDay() + 6) % 7) * 86_400_000);
  const nextMonday = new Date(monday.getTime() + 7 * 86_400_000);
  const firstWeek = new Date(monday.getTime() - 7 * 7 * 86_400_000);

  try {
    [{ items: statements }, commission, { items: disputes }, weeks, thisWeek] = await Promise.all([
      apiPage<Statement>(`/owner/restaurants/${restaurant.id}/statements`),
      api<{ current: CommissionRule | null; history: CommissionRule[] }>(`/owner/restaurants/${restaurant.id}/commission`),
      apiPage<Dispute>(`/owner/restaurants/${restaurant.id}/disputes`),
      branch.id === "" ? Promise.resolve(null) : api<Report>(`/owner/branches/${branch.id}/reports?from=${iso(firstWeek)}&to=${iso(today)}`).catch(() => null),
      branch.id === "" ? Promise.resolve(null) : api<Report>(`/owner/branches/${branch.id}/reports?from=${iso(monday)}&to=${iso(today)}`).catch(() => null),
    ]);
  } catch (error) {
    return <ErrorPanel title={t("money.loadFailed")} detail={error instanceof ApiError ? error.message : t("common.unknownError")} />;
  }

  const rule = commission.current;
  const tag = locale === "fr" ? "fr-FR" : "en-GB";
  const dayMonth = (d: Date) => new Intl.DateTimeFormat(tag, { day: "numeric", month: "short", timeZone: "UTC" }).format(d);

  // Sales per week (Monday to Sunday), oldest first, this week last.
  const weekly = Array.from({ length: 8 }, (_, i) => {
    const start = new Date(firstWeek.getTime() + i * 7 * 86_400_000);
    const end = new Date(start.getTime() + 6 * 86_400_000);
    const total = (weeks?.daily ?? [])
      .filter((d) => d.date >= iso(start) && d.date <= iso(end))
      .reduce((sum, d) => sum + d.revenue_centimes, 0);
    return { start, total, current: i === 7 };
  });
  const weekPeak = Math.max(0, ...weekly.map((w) => w.total));
  const lastPaid = statements.find((s) => s.status === "paid") ?? null;
  const rows: StatementRow[] = statements.map((s) => ({
    id: s.id,
    number: s.number,
    period: `${shortDate(s.period_start, locale)} – ${shortDate(s.period_end, locale)}`,
    orders: s.line_count,
    gross: money(s.gross_minor, s.currency),
    commission: money(s.commission_minor, s.currency),
    adjustments: money(s.adjustments_minor, s.currency),
    cash: (s.cash_held_minor ?? 0) > 0 ? money(s.cash_held_minor ?? 0, s.currency) : null,
    // Cash pickups: the restaurant already has the money and owes TastyLife its commission (review F1).
    net: s.net_minor < 0 ? t("money.owed", { amount: money(-s.net_minor, s.currency) }) : t("money.net", { amount: money(s.net_minor, s.currency) }),
    owed: s.net_minor < 0,
    status:
      s.status === "paid"
        ? { tone: "good" as const, label: t("money.paidOn", { date: shortDate(s.paid_at, locale), reference: s.payment_reference ?? "—" }) }
        : s.status === "carried_forward"
          ? { tone: "neutral" as const, label: t("money.carriedForward") }
          : { tone: "warn" as const, label: t(s.net_minor < 0 ? "money.awaitingYourPayment" : "money.awaitingPayment") },
    earlier: s.earlier
      ? t("money.earlierOrders", { count: s.earlier.line_count, date: shortDate(s.earlier.earliest_at, locale), amount: money(s.earlier.gross_minor, s.currency) })
      : null,
  }));

  return (
    <>
      <PageHeader title={t("nav.money")} />

      <div className="grid gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.6fr)] [&>*]:min-w-0">
        <section aria-labelledby="this-week" className="rounded-[1.25rem] bg-feature p-6 text-on-feature">
          <div className="flex flex-wrap items-center justify-between gap-3">
            <h2 id="this-week" className="text-sm text-feature-muted">
              {t("money.thisWeek")}
            </h2>
            <span className="rounded-full bg-white/10 px-2.5 py-1 text-xs font-semibold text-brand">
              {t("money.nextStatement", { date: new Intl.DateTimeFormat(tag, { weekday: "long", day: "numeric", month: "long", timeZone: "UTC" }).format(nextMonday) })}
            </span>
          </div>
          <p className="tl-display tl-num mt-4 text-[2.5rem] font-semibold leading-none tracking-[-0.02em]">
            {thisWeek ? money(thisWeek.revenue_centimes, thisWeek.currency) : "—"}
          </p>
          <p className="mt-3 text-sm text-feature-muted">
            {t("money.salesSince", { date: dayMonth(monday) })}
          </p>
          <dl className="mt-5 space-y-2.5 border-t border-feature-line pt-4 text-sm">
            <div className="flex justify-between gap-4">
              <dt className="text-feature-muted">{t("money.deliveredOrders")}</dt>
              <dd className="tl-num">{thisWeek?.orders_delivered ?? "—"}</dd>
            </div>
            <div className="flex justify-between gap-4">
              <dt className="text-feature-muted">{t("money.fee")}</dt>
              <dd className="tl-num text-right">
                {rule === null
                  ? t("money.noFee")
                  : t("money.feeRule", {
                      percent: (rule.percent_bps / 100).toLocaleString(tag),
                      fixed: money(rule.fixed_minor, rule.currency),
                    })}
              </dd>
            </div>
            {lastPaid && (
              <div className="flex justify-between gap-4">
                <dt className="text-feature-muted">{t("money.lastPaid")}</dt>
                <dd className="tl-num text-right">
                  {money(lastPaid.net_minor, lastPaid.currency)}, {shortDate(lastPaid.paid_at, locale)}
                </dd>
              </div>
            )}
          </dl>
        </section>

        <section aria-labelledby="weekly-sales" className="rounded-[1.25rem] border border-line bg-surface p-6">
          <div className="flex items-baseline justify-between gap-3">
            <h2 id="weekly-sales" className="text-[1.0625rem] font-semibold text-ink">
              {t("money.weeklySales")}
            </h2>
            <span className="text-sm text-ink-subtle">{t("money.lastWeeks", { count: 8 })}</span>
          </div>
          <div className="mt-6 flex h-44 items-end gap-1.5 sm:gap-3" role="list">
            {weekly.map((week) => (
              <div key={week.start.toISOString()} role="listitem" className="flex h-full flex-1 flex-col justify-end" title={`${dayMonth(week.start)}: ${money(week.total)}`}>
                <div
                  className={`rounded-t-lg ${week.current ? "bg-brand" : week.total > 0 ? "bg-ink dark:bg-ink-subtle/70" : "bg-line"}`}
                  style={{ height: `${weekPeak > 0 && week.total > 0 ? Math.max(4, (week.total / weekPeak) * 100) : 2}%` }}
                />
              </div>
            ))}
          </div>
          <div className="mt-2 flex gap-1.5 text-[0.65rem] text-ink-subtle sm:gap-3 sm:text-xs">
            {weekly.map((week) => (
              <span key={week.start.toISOString()} className="tl-num flex-1 text-center">
                {dayMonth(week.start)}
              </span>
            ))}
          </div>
        </section>
      </div>

      <section aria-labelledby="statements" className="space-y-3">
        <div>
          <h2 id="statements" className="text-[1.0625rem] font-semibold">{t("money.statements")}</h2>
          <p className="text-sm text-ink-muted">
            {t("money.statementsNote")}{" "}
            {rule !== null &&
              t("money.commissionRule", {
                percent: (rule.percent_bps / 100).toLocaleString(tag),
                fixed: money(rule.fixed_minor, rule.currency),
                since: shortDate(rule.effective_from, locale),
              })}
          </p>
        </div>
        {statements.length === 0 ? <Empty title={t("money.noStatements")} /> : <StatementsTable rows={rows} />}
      </section>

      <Card title={t("money.disputes")} detail={t("money.disputesNote")}>
        {disputes.length === 0 ? (
          <Empty title={t("money.noDisputes")} />
        ) : (
          <ul className="divide-y divide-line text-sm">
            {disputes.map((d) => (
              <li key={d.id} className="py-3 first:pt-0 last:pb-0">
                <p className="flex flex-wrap items-center gap-x-3 gap-y-1">
                  <span className="font-semibold">{d.order_reference}</span>
                  <span>{d.reason}</span>
                  <Pill tone={DISPUTE_TONE[d.status]}>{t(`money.disputeStatus.${d.status}`)}</Pill>
                  <span className="text-ink-subtle">{t(d.opened_by_party === "customer" ? "money.byCustomer" : "money.byYou")}</span>
                </p>
                {d.description && <p className="mt-1 text-black/70">{d.description}</p>}
                {/* Says which way the money goes (QA D10). */}
                {d.resolution_amount_minor !== null && d.resolution_amount_minor > 0 && (
                  <p className="mt-1">
                    {d.resolution_code === "credit_restaurant"
                      ? t("money.creditedOnStatement", { amount: money(d.resolution_amount_minor, d.currency) })
                      : d.resolution_code === "refund_customer"
                        ? t("money.takenOffStatement", { amount: money(d.resolution_amount_minor, d.currency) })
                        : t("money.givenToCustomer", { amount: money(d.resolution_amount_minor, d.currency) })}
                  </p>
                )}
                {(d.status === "open" || d.status === "investigating") && (
                  <div className="mt-2">
                    <ActionForm action={commentOnDispute} submitLabel={t("money.addNote")} quiet>
                      <input type="hidden" name="dispute" value={d.id} />
                      <input name="note" required maxLength={2000} placeholder={t("money.notePlaceholder")} className="min-h-10 w-full max-w-md rounded-control border px-3" />
                    </ActionForm>
                  </div>
                )}
              </li>
            ))}
          </ul>
        )}
      </Card>
    </>
  );
}
