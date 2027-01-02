import { ActionForm } from "@/components/action-form";
import { Empty, ErrorPanel, PageHeader, Pill } from "@/components/ui";
import { StatementsTable, type StatementRow } from "@/components/statements-table";
import { ApiError, api, apiPage, money } from "@/lib/api";
import { commentOnDispute } from "@/lib/catalogue-actions";
import type { CommissionRule, Dispute, Statement } from "@/lib/catalogue-types";
import type { Report } from "@/lib/types";
import { dayMonth, intlTag, shortDate } from "@/lib/format";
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
  let compliance: { payout_account?: { in_use: { label: string } | null } } | null;
  let thisWeek: Report | null;

  // Kinshasa dates: this week from Monday.
  const iso = (d: Date) => new Intl.DateTimeFormat("en-CA", { timeZone: "Africa/Kinshasa" }).format(d);
  const today = new Date(`${iso(new Date())}T12:00:00Z`);
  const monday = new Date(today.getTime() - ((today.getUTCDay() + 6) % 7) * 86_400_000);
  const nextMonday = new Date(monday.getTime() + 7 * 86_400_000);

  try {
    [{ items: statements }, commission, { items: disputes }, compliance, thisWeek] = await Promise.all([
      apiPage<Statement>(`/owner/restaurants/${restaurant.id}/statements`),
      api<{ current: CommissionRule | null; history: CommissionRule[] }>(`/owner/restaurants/${restaurant.id}/commission`),
      apiPage<Dispute>(`/owner/restaurants/${restaurant.id}/disputes`),
      // Where the money goes (the payout account in use), for the page's first line.
      api<{ payout_account?: { in_use: { label: string } | null } }>(`/owner/restaurants/${restaurant.id}/compliance`).catch(() => null),
      branch.id === "" ? Promise.resolve(null) : api<Report>(`/owner/branches/${branch.id}/reports?from=${iso(monday)}&to=${iso(today)}`).catch(() => null),
    ]);
  } catch (error) {
    return <ErrorPanel title={t("money.loadFailed")} detail={error instanceof ApiError ? error.message : t("common.unknownError")} />;
  }

  const rule = commission.current;
  const tag = intlTag(locale);
  const lastPaid = statements.find((s) => s.status === "paid") ?? null;
  const rows: StatementRow[] = statements.map((s) => ({
    id: s.id,
    number: s.number,
    period: `${dayMonth(s.period_start, locale)} – ${dayMonth(s.period_end, locale)}`,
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

  const fee = (orders: number, revenue: number) =>
    rule === null ? 0 : Math.round((revenue * rule.percent_bps) / 10_000) + orders * rule.fixed_minor;
  const weekRevenue = thisWeek?.revenue_centimes ?? null;
  const weekOrders = thisWeek?.orders_delivered ?? 0;
  const weekToYou = weekRevenue === null ? null : Math.max(0, weekRevenue - fee(weekOrders, weekRevenue));
  const payout = compliance?.payout_account?.in_use ?? null;
  const nextLabel = new Intl.DateTimeFormat(tag, { weekday: "long", day: "numeric", month: "short", timeZone: "UTC" }).format(nextMonday);

  return (
    <>
      <PageHeader
        title={t("nav.money")}
        detail={[payout ? t("money.paidTo", { account: payout.label }) : t("money.noPayoutAccount"), t("money.everyMonday")].join(" · ")}
        actions={
          statements.length > 0 && (
            <a href={`/downloads/statements?restaurant=${restaurant.id}`} className="inline-flex min-h-11 items-center rounded-control border border-line-strong bg-surface px-4 text-sm font-bold text-ink hover:bg-muted">
              {t("money.downloadAll")}
            </a>
          )
        }
      />

      <div className="grid gap-4 lg:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)_minmax(0,1fr)] [&>*]:min-w-0">
        <section aria-labelledby="this-week" className="rounded-panel bg-[#2B2826] p-6 text-snow shadow-[0_18px_40px_rgba(20,16,12,.18)]">
          <h2 id="this-week" className="text-sm text-snow/70">
            {t("money.thisWeekPaid", { date: nextLabel })}
          </h2>
          <p className="tl-num mt-2 text-[2.25rem] font-extrabold leading-none tracking-[-0.02em]">
            {weekToYou === null ? "—" : money(weekToYou, thisWeek?.currency)}
          </p>
          <p className="mt-2 text-sm text-snow/70">
            {t("money.deliveredCount", { count: weekOrders })} · {rule === null ? t("money.deliveredSales") : t("money.afterFee")}
          </p>
        </section>

        <section aria-labelledby="fee" className="rounded-panel border bg-surface p-6">
          <h2 id="fee" className="text-sm text-ink-muted">{t("money.fee")}</h2>
          <p className="tl-num mt-2 text-2xl font-extrabold text-ink">
            {rule === null
              ? t("money.noFee")
              : rule.fixed_minor > 0
                ? `${(rule.percent_bps / 100).toLocaleString(tag)}% + ${money(rule.fixed_minor, rule.currency)}`
                : `${(rule.percent_bps / 100).toLocaleString(tag)}%`}
          </p>
          <p className="mt-1 text-sm text-ink-muted">
            {rule === null ? t("money.noFeeDetail") : t("money.perOrderSince", { since: shortDate(rule.effective_from, locale) })}
          </p>
        </section>

        <section aria-labelledby="last-payment" className="rounded-panel border bg-surface p-6">
          <h2 id="last-payment" className="text-sm text-ink-muted">{t("money.lastPaid")}</h2>
          <p className="tl-num mt-2 text-2xl font-extrabold text-ink">{lastPaid ? money(lastPaid.net_minor, lastPaid.currency) : "—"}</p>
          <p className={`mt-1 text-sm ${lastPaid ? "font-bold text-success" : "text-ink-muted"}`}>
            {lastPaid
              ? t("money.paidOnRef", { date: shortDate(lastPaid.paid_at, locale), reference: lastPaid.payment_reference ?? "—" })
              : t("money.noPaymentYet")}
          </p>
        </section>
      </div>

      <div className="grid items-start gap-4 2xl:grid-cols-[minmax(0,1.6fr)_minmax(0,1fr)] [&>*]:min-w-0">
        <section aria-labelledby="statements" className="rounded-panel border bg-surface p-5">
          <h2 id="statements" className="text-[0.9375rem] font-extrabold text-ink">{t("money.statements")}</h2>
          <p className="mb-3 mt-0.5 text-sm text-ink-muted">{t("money.statementsNote")}</p>
          {statements.length === 0 ? <Empty title={t("money.noStatements")} /> : <StatementsTable rows={rows} />}
        </section>

        <section aria-labelledby="disputes" className="rounded-panel border bg-surface p-5">
          <h2 id="disputes" className="text-[0.9375rem] font-extrabold text-ink">{t("money.disputes")}</h2>
          <p className="mb-3 mt-0.5 text-sm text-ink-muted">{t("money.disputesNote")}</p>
          {disputes.length === 0 ? (
            <Empty title={t("money.noDisputes")} />
          ) : (
            <ul className="space-y-2.5 text-sm">
              {disputes.map((d) => (
                <li key={d.id} className="rounded-xl border border-line p-3">
                  <p className="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <span className="font-semibold">{d.order_reference}</span>
                    <span>{d.reason}</span>
                    <Pill tone={DISPUTE_TONE[d.status]}>{t(`money.disputeStatus.${d.status}`)}</Pill>
                    <span className="text-ink-subtle">{t(d.opened_by_party === "customer" ? "money.byCustomer" : "money.byYou")}</span>
                  </p>
                  {d.description && <p className="mt-1 text-ink-muted">{d.description}</p>}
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
        </section>
      </div>
    </>
  );
}
