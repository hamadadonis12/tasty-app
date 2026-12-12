import Link from "next/link";

import { LoadFailure } from "@/components/load-failure";
import { Card, Empty, Table } from "@/components/ui";
import type { FinanceOverview } from "@/lib/advanced-types";
import { ApiError, api, money, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

const DAY = /^\d{4}-\d{2}-\d{2}$/;

/**
 * The finance overview (close-out): for a period, the money that came in
 * (mobile money, drivers' cash), went out (refunds, payouts), commission,
 * what restaurants are still owed, and the cash each driver holds. Every
 * figure stays in its own currency. Downloadable as a spreadsheet.
 */
export default async function FinanceOverviewPage({ searchParams }: { searchParams: Promise<{ from?: string; to?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const { from, to } = await searchParams;
  const query = new URLSearchParams();
  if (from && DAY.test(from)) query.set("from", from);
  if (to && DAY.test(to)) query.set("to", to);

  let data: FinanceOverview;
  try {
    data = await api<FinanceOverview>(`/admin/finance/overview?${query}`);
  } catch (error) {
    return <LoadFailure what={t("fin.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const rows = (list: { currency: string; count: number; amount_minor: number }[]) =>
    list.length === 0 ? <span className="text-black/50">—</span> : list.map((r) => <span key={r.currency} className="block tabular-nums">{t("fin.amountCount", { amount: money(r.amount_minor, r.currency), count: r.count })}</span>);

  return (
    <>
      <div className="flex flex-wrap items-baseline justify-between gap-2">
        <h1 className="text-xl font-semibold">{t("fin.title")}</h1>
        <Link href="/finance" className="text-sm underline">
          {t("fin.statements")}
        </Link>
      </div>

      <Card>
        <form method="get" className="flex flex-wrap items-end gap-3 text-sm">
          <label className="flex flex-col text-xs">
            <span className="text-black/65">{t("fin.from")}</span>
            <input type="date" name="from" defaultValue={from ?? data.from.slice(0, 10)} className="rounded-lg border border-black/20 px-2 py-1 text-sm" />
          </label>
          <label className="flex flex-col text-xs">
            <span className="text-black/65">{t("fin.to")}</span>
            <input type="date" name="to" defaultValue={to ?? data.to.slice(0, 10)} className="rounded-lg border border-black/20 px-2 py-1 text-sm" />
          </label>
          <button type="submit" className="rounded-lg bg-primary px-3 py-1.5 text-xs font-semibold text-on-primary">
            {t("fin.show")}
          </button>
          <a href={`/downloads/finance-overview?${query}`} className="text-xs underline">
            {t("fin.download")}
          </a>
        </form>
        <p className="mt-2 text-xs text-black/55">{t("fin.period", { from: shortDateTime(data.from, locale), to: shortDateTime(data.to, locale) })}</p>
      </Card>

      <div className="grid gap-5 md:grid-cols-2">
        <Card title={t("fin.moneyIn")}>
          <dl className="space-y-3 text-sm">
            <div>
              <dt className="text-xs text-black/60">{t("fin.mobileMoney")}</dt>
              <dd>
                {data.money_in.mobile_money.length === 0 ? (
                  <span className="text-black/50">—</span>
                ) : (
                  data.money_in.mobile_money.map((r) => (
                    <span key={`${r.currency}-${r.provider}`} className="block tabular-nums">
                      {r.provider}: {t("fin.amountCount", { amount: money(r.amount_minor, r.currency), count: r.count })}
                    </span>
                  ))
                )}
              </dd>
            </div>
            <div>
              <dt className="text-xs text-black/60">{t("fin.cashCollected")}</dt>
              <dd>{rows(data.money_in.driver_cash_collected)}</dd>
            </div>
            <div>
              <dt className="text-xs text-black/60">{t("fin.cashHandedIn")}</dt>
              <dd>{rows(data.money_in.driver_cash_handed_in)}</dd>
            </div>
          </dl>
        </Card>

        <Card title={t("fin.moneyOut")}>
          <dl className="space-y-3 text-sm">
            <div>
              <dt className="text-xs text-black/60">{t("fin.refunds")}</dt>
              <dd>{rows(data.money_out.refunds)}</dd>
            </div>
            <div>
              <dt className="text-xs text-black/60">{t("fin.refundsOwed")}</dt>
              <dd>{rows(data.money_out.refunds_owed)}</dd>
            </div>
            <div>
              <dt className="text-xs text-black/60">{t("fin.restaurantPayouts")}</dt>
              <dd>{rows(data.money_out.restaurant_payouts)}</dd>
            </div>
            <div>
              <dt className="text-xs text-black/60">{t("fin.driverPayouts")}</dt>
              <dd>{rows(data.money_out.driver_payouts)}</dd>
            </div>
          </dl>
        </Card>

        <Card title={t("fin.commission")}>
          {data.commission.length === 0 ? (
            <Empty title={t("fin.noCommission")} />
          ) : (
            <ul className="space-y-1 text-sm">
              {data.commission.map((c) => (
                <li key={c.currency} className="tabular-nums">
                  {t("fin.commissionLine", { commission: money(c.commission_minor, c.currency), sales: money(c.food_sales_minor, c.currency), orders: c.orders })}
                </li>
              ))}
            </ul>
          )}
          <p className="mt-2 text-xs text-black/55">{t("fin.commissionNote")}</p>
        </Card>

        <Card title={t("fin.payoutsDue")}>
          {rows(data.restaurant_payouts_due)}
          <p className="mt-2 text-xs text-black/55">{t("fin.payoutsDueNote")}</p>
        </Card>
      </div>

      <Card title={t("fin.driverCash")}>
        {data.driver_cash.totals.length > 0 && (
          <p className="mb-3 text-sm">
            {data.driver_cash.totals.map((tot) => (
              <span key={tot.currency} className="mr-4 tabular-nums">
                {t("fin.cashTotal", { amount: money(tot.held_minor, tot.currency), count: tot.drivers })}
              </span>
            ))}
          </p>
        )}
        {data.driver_cash.drivers.length === 0 ? (
          <Empty title={t("fin.noCash")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("fin.driver")}</th>
                <th className="py-2 pr-3">{t("fin.holds")}</th>
                <th className="py-2 pr-3">{t("fin.lastHandIn")}</th>
              </tr>
            }
          >
            {data.driver_cash.drivers.map((d) => (
              <tr key={`${d.driver_id}-${d.currency}`}>
                <td className="py-2 pr-3">
                  {d.driver_id ? (
                    <Link href={`/drivers/${d.driver_id}`} className="underline">
                      {d.name ?? d.driver_id}
                    </Link>
                  ) : (
                    d.name
                  )}
                </td>
                <td className="py-2 pr-3 tabular-nums">{money(d.held_minor, d.currency)}</td>
                <td className="py-2 pr-3 text-black/60">{d.last_hand_in_at ? shortDateTime(d.last_hand_in_at, locale) : t("fin.never")}</td>
              </tr>
            ))}
          </Table>
        )}
        {data.driver_cash.truncated && <p className="mt-2 text-xs text-amber-800">{t("fin.truncated")}</p>}
      </Card>
    </>
  );
}
