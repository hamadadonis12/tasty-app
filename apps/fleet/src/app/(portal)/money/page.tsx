import type { Metadata } from "next";
import Link from "next/link";
import { redirect } from "next/navigation";

import { HandInButton } from "@/components/driver-actions";
import { Avatar, Kpi, PageHead, Pill } from "@/components/kit";
import { api } from "@/lib/api";
import { money, shortDate, weekRange } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import { currentFleet } from "@/lib/session";
import type { Money, StatementWeek } from "@/lib/types";

export const metadata: Metadata = { title: "Money and cash" };

/** Money and cash of the approved design (owners only): what TastyLife pays each week, refunds charged, and cash still with drivers. */
export default async function MoneyPage({ searchParams }: { searchParams: Promise<{ period?: string }> }) {
  const me = await currentFleet();
  if (me.role === "dispatcher") redirect("/");
  const { period } = await searchParams;
  const four = period === "4w";

  const t = await getT();
  const locale = await getLocale();
  const tz = me.city.timezone ?? "Africa/Kinshasa";
  const [data, weeks] = await Promise.all([api<Money>("/fleet/money"), api<StatementWeek[]>("/fleet/statements").catch(() => [] as StatementWeek[])]);
  const main = data.next_payout.find((p) => p.currency === data.currency) ?? data.next_payout[0];
  const currency = main?.currency ?? data.currency;
  const recent = weeks.filter((w) => w.currency === currency).slice(0, 4);
  const cashTotal = data.cash_by_driver.filter((c) => c.currency === currency).reduce((sum, c) => sum + c.held_minor, 0);
  const over = data.cash_by_driver.filter((c) => c.level === "over").length;
  const limit = data.cash_by_driver.find((c) => c.limit_minor !== null)?.limit_minor ?? null;
  const statusTone = { paid: "green", issued: "amber", part_paid: "amber" } as const;

  const fees = four ? recent.reduce((s, w) => s + w.fees_minor, 0) : (main?.deliveries_minor ?? 0) + (main?.tips_minor ?? 0);
  const refunds = four ? recent.reduce((s, w) => s + w.refunds_minor, 0) : 0;
  const paid = four ? recent.reduce((s, w) => s + w.net_minor, 0) : (main?.estimate_minor ?? 0);
  const series = [...recent].reverse().map((w) => w.net_minor);

  return (
    <main className="main">
      <PageHead title={t("money.title")} intro={t("money.intro")}>
        <nav className="seg" aria-label={t("money.period")}>
          <Link href="/money" aria-current={!four ? "page" : undefined}>
            {t("shifts.thisWeek")}
          </Link>
          <Link href="/money?period=4w" aria-current={four ? "page" : undefined}>
            {t("money.last4")}
          </Link>
        </nav>
        <a className="btn-ink" href="/statements/all/download?format=csv">
          {t("money.downloadAll")}
        </a>
      </PageHead>

      <div className="kpis">
        <Kpi
          dark
          label={four ? t("money.paidLast4") : paid < 0 ? t("money.cashOwed") : t("money.paidNext", { date: shortDate(data.next_statement_at, locale, tz) })}
          // A negative payout means the drivers hold more cash than was earned:
          // said as cash to hand in, not as a minus amount "paid".
          value={money(!four && paid < 0 ? -paid : paid, currency)}
          note={four ? t("money.weeksCount", { count: recent.length }) : paid < 0 ? t("money.cashOwedNote") : t("money.soFar")}
          trend={paid >= 0 ? "up" : "down"}
          series={four ? series : undefined}
        />
        <Kpi label={t("money.deliveryFees")} value={money(fees, currency)} note={four ? t("money.deliveriesCount", { count: recent.reduce((s, w) => s + w.deliveries, 0) }) : t("money.sinceLastStatement")} trend="up" />
        <Kpi label={t("money.refundsCharged")} value={money(Math.abs(refunds), currency)} note={four ? null : t("money.refundsOnStatement")} trend={refunds < 0 ? "down" : null} />
        <Kpi label={t("live.cashWithDrivers")} value={money(cashTotal, currency)} note={over > 0 ? t("live.overLimit", { count: over }) : t("live.driversHolding", { count: data.cash_by_driver.length })} trend={over > 0 ? "down" : null} />
      </div>

      <div className="grid items-start gap-4 xl:grid-cols-[minmax(0,1.45fr)_minmax(0,1fr)]">
        <section className="panel overflow-x-auto">
          <h2 className="panel-title px-4 pt-4 pb-1">{t("money.statements")}</h2>
          <table className="tbl">
            <thead>
              <tr>
                <th scope="col">{t("money.week")}</th>
                <th scope="col">{t("money.deliveries")}</th>
                <th scope="col">{t("money.feesEarned")}</th>
                <th scope="col">{t("money.refunds")}</th>
                <th scope="col">{t("money.youGet")}</th>
                <th scope="col">{t("money.status")}</th>
                <th scope="col">
                  <span className="sr-only">PDF</span>
                </th>
              </tr>
            </thead>
            <tbody className="num">
              {weeks.length === 0 && (
                <tr>
                  <td colSpan={7} className="py-8 text-center text-[var(--kit-muted)]">
                    {t("money.noStatements")}
                  </td>
                </tr>
              )}
              {weeks.map((w) => (
                <tr key={`${w.week}-${w.currency}`}>
                  <td>
                    <Link href={`/money/${w.week}`} className="strong no-underline hover:underline">
                      {weekRange(w.period_start, w.period_end, locale, tz)}
                    </Link>
                  </td>
                  <td>{w.deliveries}</td>
                  <td>{money(w.fees_minor, w.currency)}</td>
                  <td className={w.refunds_minor < 0 ? "text-[var(--pill-red)]" : ""}>{money(w.refunds_minor, w.currency)}</td>
                  <td className="strong">{money(w.net_minor, w.currency)}</td>
                  <td>
                    <Pill tone={statusTone[w.status]}>{w.status === "paid" && w.paid_at ? t("money.paidOn", { date: shortDate(w.paid_at, locale, tz) }) : t(`money.status.${w.status}`)}</Pill>
                  </td>
                  <td>
                    <a className="btn-quiet" href={`/statements/${w.week}/download?format=pdf`}>
                      PDF
                    </a>
                  </td>
                </tr>
              ))}
              {main && (
                <tr>
                  <td className="strong">{t("money.thisWeekSoFar")}</td>
                  <td>–</td>
                  <td>{money(main.deliveries_minor + main.tips_minor, main.currency)}</td>
                  <td>–</td>
                  <td className="strong">{money(main.estimate_minor, main.currency)}</td>
                  <td>
                    <Pill tone="amber">{t("money.paysOn", { date: shortDate(data.next_statement_at, locale, tz) })}</Pill>
                  </td>
                  <td />
                </tr>
              )}
            </tbody>
          </table>
          <p className="m-0 px-4 py-3 text-[12px] text-[var(--kit-muted)]">{t("money.refundNote")}</p>
        </section>

        <section className="panel panel-pad">
          <div className="mb-1 flex items-center gap-2">
            <h2 className="panel-title flex-1">{t("money.cashToHandIn")}</h2>
            {cashTotal > 0 && <Pill tone="amber">{money(cashTotal, currency)}</Pill>}
          </div>
          {data.cash_by_driver.length === 0 && <p className="m-0 py-2 text-[13px] text-[var(--kit-muted)]">{t("money.noCash")}</p>}
          {data.cash_by_driver.map((c) => (
            <div key={c.driver_id} className="flex items-center gap-3 border-t border-[var(--kit-row)] py-2.5 first:border-t-0">
              <Avatar name={c.name} size={30} />
              <span className="min-w-0 flex-1">
                <span className="block truncate text-[13px] font-bold text-[var(--strong)]">{c.name}</span>
                <span className="block text-[12px] text-[var(--kit-muted)]">{c.level === "over" ? t("money.overLimit") : c.level === "warning" ? t("money.nearLimit") : t("money.holding")}</span>
              </span>
              <span className="num text-[13px] font-extrabold text-[var(--strong)]">{money(c.held_minor, c.currency)}</span>
              <HandInButton driverId={c.driver_id} name={c.name ?? ""} held={[{ currency: c.currency, held_minor: c.held_minor }]} compact />
            </div>
          ))}
          <p className="m-0 mt-3 text-[12px] text-[var(--kit-muted)]">{limit === null ? t("money.noLimitNote") : t("money.limitNote", { limit: money(limit, currency) })}</p>
          {data.fleet_holds.some((h) => h.held_minor > 0) && (
            <div className="mt-3 rounded-[12px] bg-[var(--kit-seg)] px-3 py-2.5 text-[12px]">
              {t("money.companyHolds", { amount: data.fleet_holds.map((h) => money(h.held_minor, h.currency)).join(" · ") })}
            </div>
          )}
        </section>
      </div>
    </main>
  );
}
