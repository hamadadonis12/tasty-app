import { ActionForm } from "@/components/action-form";
import { Card, Empty, ErrorPanel, PageHeader, Pill } from "@/components/ui";
import { StatementsTable, type StatementRow } from "@/components/statements-table";
import { ApiError, api, apiPage, money } from "@/lib/api";
import { commentOnDispute } from "@/lib/catalogue-actions";
import type { CommissionRule, Dispute, Statement } from "@/lib/catalogue-types";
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

  try {
    [{ items: statements }, commission, { items: disputes }] = await Promise.all([
      apiPage<Statement>(`/owner/restaurants/${restaurant.id}/statements`),
      api<{ current: CommissionRule | null; history: CommissionRule[] }>(`/owner/restaurants/${restaurant.id}/commission`),
      apiPage<Dispute>(`/owner/restaurants/${restaurant.id}/disputes`),
    ]);
  } catch (error) {
    return <ErrorPanel title={t("money.loadFailed")} detail={error instanceof ApiError ? error.message : t("common.unknownError")} />;
  }

  const rule = commission.current;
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
      <PageHeader
        title={t("nav.money")}
        detail={
          rule === null
            ? t("money.noCommission")
            : t("money.commissionRule", {
                percent: (rule.percent_bps / 100).toLocaleString(locale === "fr" ? "fr-FR" : "en-GB"),
                fixed: money(rule.fixed_minor, rule.currency),
                since: shortDate(rule.effective_from, locale),
              })
        }
      />

      <section aria-labelledby="statements" className="space-y-3">
        <div>
          <h2 id="statements" className="text-[1.0625rem] font-semibold">{t("money.statements")}</h2>
          <p className="text-sm text-ink-muted">{t("money.statementsNote")}</p>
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
