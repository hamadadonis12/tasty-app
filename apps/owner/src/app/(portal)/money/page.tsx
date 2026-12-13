import { ActionForm } from "@/components/action-form";
import { Card, Empty, ErrorPanel, Pill } from "@/components/ui";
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

  return (
    <>
      <h1 className="text-xl font-semibold">{t("money.title", { restaurant: restaurant.name })}</h1>

      <Card title={t("money.commission")}>
        {rule === null ? (
          <p className="text-sm">{t("money.noCommission")}</p>
        ) : (
          <p className="text-sm">
            {t("money.commissionRule", {
              percent: (rule.percent_bps / 100).toLocaleString(locale === "fr" ? "fr-FR" : "en-GB"),
              fixed: money(rule.fixed_minor, rule.currency),
              since: shortDate(rule.effective_from, locale),
            })}
          </p>
        )}
      </Card>

      <Card title={t("money.statements")}>
        {statements.length === 0 ? (
          <Empty title={t("money.noStatements")} detail={t("money.statementsNote")} />
        ) : (
          <ul className="divide-y divide-black/5 text-sm">
            {statements.map((s) => (
              <li key={s.id} className="flex flex-wrap items-center justify-between gap-2 py-3">
                <span>
                  <span className="font-semibold">{s.number}</span>{" "}
                  <span className="text-black/60">
                    {shortDate(s.period_start, locale)} — {shortDate(s.period_end, locale)} · {t("money.orders", { count: s.line_count })}
                  </span>
                  {/* Older orders no earlier statement had are paid here too (QA S1). */}
                  {s.earlier && (
                    <span className="block text-xs text-black/65" data-testid="statement-earlier">
                      {t("money.earlierOrders", {
                        count: s.earlier.line_count,
                        date: shortDate(s.earlier.earliest_at, locale),
                        amount: money(s.earlier.gross_minor, s.currency),
                      })}
                    </span>
                  )}
                  <span className="block tabular-nums">
                    {(s.cash_held_minor ?? 0) > 0
                      ? t("money.breakdownWithCash", {
                          gross: money(s.gross_minor, s.currency),
                          commission: money(s.commission_minor, s.currency),
                          adjustments: money(s.adjustments_minor, s.currency),
                          cash: money(s.cash_held_minor ?? 0, s.currency),
                        })
                      : t("money.breakdown", {
                          gross: money(s.gross_minor, s.currency),
                          commission: money(s.commission_minor, s.currency),
                          adjustments: money(s.adjustments_minor, s.currency),
                        })}{" "}
                    {/* Cash pickups: the restaurant already has the money and
                        owes TastyLife its commission (review F1). */}
                    <strong>
                      {s.net_minor < 0
                        ? t("money.owed", { amount: money(-s.net_minor, s.currency) })
                        : t("money.net", { amount: money(s.net_minor, s.currency) })}
                    </strong>
                  </span>
                </span>
                <span className="flex items-center gap-3">
                  {s.status === "paid" ? (
                    <Pill tone="good">{t("money.paidOn", { date: shortDate(s.paid_at, locale), reference: s.payment_reference ?? "—" })}</Pill>
                  ) : s.status === "carried_forward" ? (
                    <Pill tone="neutral">{t("money.carriedForward")}</Pill>
                  ) : (
                    <Pill tone="warn">{t(s.net_minor < 0 ? "money.awaitingYourPayment" : "money.awaitingPayment")}</Pill>
                  )}
                  <a className="underline" href={`/statements/${s.id}/pdf`}>PDF</a>
                  <a className="underline" href={`/statements/${s.id}/csv`}>CSV</a>
                </span>
              </li>
            ))}
          </ul>
        )}
      </Card>

      <Card title={t("money.disputes")}>
        <p className="mb-3 text-sm text-black/70">{t("money.disputesNote")}</p>
        {disputes.length === 0 ? (
          <Empty title={t("money.noDisputes")} />
        ) : (
          <ul className="space-y-3 text-sm">
            {disputes.map((d) => (
              <li key={d.id} className="rounded-xl border border-black/10 p-3">
                <p>
                  <span className="font-semibold">{d.order_reference}</span> · {d.reason} ·{" "}
                  <Pill tone={DISPUTE_TONE[d.status]}>{t(`money.disputeStatus.${d.status}`)}</Pill>{" "}
                  <span className="text-black/60">{t(d.opened_by_party === "customer" ? "money.byCustomer" : "money.byYou")}</span>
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
                      <input name="note" required maxLength={2000} placeholder={t("money.notePlaceholder")} className="min-h-11 min-w-64 rounded-xl border border-black/15 bg-white px-3" />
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
