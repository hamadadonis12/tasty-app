import Link from "next/link";

import { FigureCard } from "@/components/figure-card";
import { LoadFailure } from "@/components/load-failure";
import { PageHeader } from "@/components/page";
import { Dot } from "@/components/restaurant-head";
import { initials } from "@/components/ui";
import { ApiError, api, money } from "@/lib/api";
import { BUSINESS_TIME_ZONE, intlTag, shortMoney, waitLength } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";
import { compare } from "@/lib/overview";
import { DateField } from "@/components/date-time-fields";

export const dynamic = "force-dynamic";

const DAY = /^\d{4}-\d{2}-\d{2}$/;
const PERIODS = ["week", "month", "custom"] as const;
type Period = (typeof PERIODS)[number];

type Board = {
  period: Period;
  from: string;
  to: string;
  currency: string;
  money_in_minor: number;
  money_in_before_minor: number;
  revenue_minor: number;
  revenue_before_minor: number;
  orders: number;
  by_day: { date: string; sales_minor: number; owed_minor: number }[];
  to_pay_minor: number;
  to_pay_count: number;
  next_statements_on: string;
  payout_runs: { party: "restaurant" | "fleet" | "driver"; statements: number; amount_minor: number; companies: number | null }[];
  refund_charges: { count: number; amount_minor: number };
  cash: { held_minor: number; drivers: number; over_hours: number; hours: number; longest: { driver_id: string | null; name: string | null; held_minor: number; since: string | null }[] };
  providers: { method: string; payments: number; amount_minor: number; state: "working" | "some_failures" | "failing" }[];
  cash_today_minor: number;
};

function isBoard(x: unknown): x is Board {
  const b = x as Board | null;
  return !!b && typeof b === "object" && Array.isArray(b.by_day) && Array.isArray(b.payout_runs) && !!b.cash && Array.isArray(b.providers);
}

const PANEL = "rounded-2xl border bg-surface p-[18px]";
const STATE: Record<string, string> = {
  working: "bg-[var(--k-good-bg)] text-[var(--k-good-text)]",
  some_failures: "bg-[var(--k-warn-bg)] text-[var(--k-warn-text)]",
  failing: "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]",
};
const METHODS = ["mpesa", "airtel_money", "orange_money", "card"];

/** Minutes since a moment (read once per request, on the server). */
function minutesSince(iso: string): number {
  return (Date.now() - new Date(iso).getTime()) / 60000;
}

/** Sales (dark) beside what is owed to partners (orange), one pair of bars a day. */
function DayBars({ days, labels, sales, owed }: { days: Board["by_day"]; labels: string[]; sales: string; owed: string }) {
  const width = 720;
  const height = 170;
  const max = Math.max(1, ...days.map((d) => d.sales_minor));
  const slot = width / Math.max(1, days.length);
  const bar = Math.min(18, slot / 3.2);
  return (
    <svg viewBox={`0 0 ${width} ${height + 22}`} className="mt-3 h-auto w-full" role="img" aria-label={`${sales} / ${owed}`}>
      {days.map((d, i) => {
        const x = i * slot + slot / 2;
        const hs = Math.max(2, (d.sales_minor / max) * height);
        const ho = Math.max(d.owed_minor > 0 ? 2 : 0, (Math.max(0, d.owed_minor) / max) * height);
        return (
          <g key={d.date}>
            <rect x={x - bar - 1} y={height - hs} width={bar} height={hs} rx={4} fill="var(--tl-text)" />
            <rect x={x + 1} y={height - ho} width={bar} height={ho} rx={4} fill="#ff9930" />
            <text x={x} y={height + 16} textAnchor="middle" fontSize="11" fill="currentColor" opacity="0.6">
              {labels[i]}
            </text>
          </g>
        );
      })}
    </svg>
  );
}

/**
 * Finance and payouts, as the portal redesign draws it (Dec 2026): money in,
 * TastyLife's revenue, what is to pay out and the cash drivers still hold;
 * sales against what is owed to partners by day; the payout runs; who holds
 * cash longest; payment providers today. Statements, the money overview and
 * analytics stay as the hub's other tabs.
 */
export default async function FinancePayoutsPage({ searchParams }: { searchParams: Promise<{ period?: string; from?: string; to?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const asked = await searchParams;
  const period: Period = PERIODS.find((p) => p === asked.period) ?? "week";
  const query = new URLSearchParams();
  if (period !== "week") query.set("period", period);
  if (period === "custom" && asked.from && DAY.test(asked.from)) query.set("from", asked.from);
  if (period === "custom" && asked.to && DAY.test(asked.to)) query.set("to", asked.to);

  let b: Board;
  try {
    const answer = await api<unknown>(`/admin/finance/board${query.size ? `?${query}` : ""}`);
    if (!isBoard(answer)) throw new Error("unexpected answer");
    b = answer;
  } catch (error) {
    return <LoadFailure what={t("fb.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const tag = intlTag(locale);
  const cur = b.currency;
  const day = (iso: string, opts: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(tag, { ...opts, timeZone: BUSINESS_TIME_ZONE }).format(new Date(iso));
  const todayIso = new Intl.DateTimeFormat("en-CA", { timeZone: BUSINESS_TIME_ZONE }).format(new Date());
  const labels = b.by_day.map((d) => (d.date === todayIso ? t("fb.today") : day(`${d.date}T12:00:00Z`, b.by_day.length > 10 ? { day: "numeric" } : { weekday: "short" })));
  const inDelta = compare(b.money_in_minor, b.money_in_before_minor, true);
  const revDelta = compare(b.revenue_minor, b.revenue_before_minor, true);
  const share = b.money_in_minor > 0 ? Math.round((b.revenue_minor / b.money_in_minor) * 1000) / 10 : null;
  const pct = (n: number) => new Intl.NumberFormat(tag, { maximumFractionDigits: 1 }).format(n);
  const vs = (d: ReturnType<typeof compare>) =>
    d === null ? null : d.direction === "flat" ? t("fb.same") : d.percent === null ? null : t(period === "week" ? "fb.vsLastWeek" : "fb.vsBefore", { percent: Math.abs(d.percent) });
  const nextRun = day(`${b.next_statements_on}T12:00:00Z`, { weekday: "long", day: "numeric", month: "short" });
  const exportQuery = new URLSearchParams({ from: b.from.slice(0, 10), to: b.to.slice(0, 10) });
  const segLink = (p: Period) => (p === "week" ? "/finance/payouts" : `/finance/payouts?period=${p}`);
  const heldFor = (since: string | null) => (since ? waitLength(minutesSince(since), locale) : null);

  return (
    <>
      <PageHeader
        title={t("fb.title")}
        description={t("fb.desc")}
        actions={
          <>
            <nav aria-label={t("fb.period")} className="tl-seg">
              {PERIODS.map((p) => (
                <Link key={p} href={segLink(p)} aria-current={p === period ? "page" : undefined}>
                  {t(`fb.${p}` as MessageKey)}
                </Link>
              ))}
            </nav>
            <Link href="/finance/overview" className="inline-flex h-10 items-center rounded-xl border border-line-strong bg-surface px-4 text-[13px] font-semibold text-ink hover:bg-muted">
              {t("fin.title")}
            </Link>
            <a href={`/downloads/finance-overview?${exportQuery}`} className="inline-flex h-10 items-center rounded-xl bg-[var(--kit-dark)] px-4 text-[13px] font-bold text-white hover:opacity-90">
              {t("fb.export")}
            </a>
          </>
        }
      />

      {period === "custom" && (
        <form method="get" action="/finance/payouts" className="flex flex-wrap items-end gap-2 text-[13px]">
          <input type="hidden" name="period" value="custom" />
          <label className="flex flex-col gap-1 font-semibold">
            {t("fb.from")}
            <DateField  name="from" defaultValue={b.from.slice(0, 10)} className="tl-search h-10 rounded-xl px-3" />
          </label>
          <label className="flex flex-col gap-1 font-semibold">
            {t("fb.to")}
            <DateField  name="to" defaultValue={b.to.slice(0, 10)} className="tl-search h-10 rounded-xl px-3" />
          </label>
          <button type="submit" className="tl-btn-quiet !h-10 !rounded-xl">
            {t("fb.show")}
          </button>
        </form>
      )}

      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <FigureCard
          dark
          label={t(`fb.moneyIn_${period}` as MessageKey)}
          value={shortMoney(b.money_in_minor, cur, locale)}
          change={vs(inDelta)}
          delta={inDelta}
          line={b.by_day.map((d) => d.sales_minor)}
          color="#f08a24"
        />
        <FigureCard
          label={t("fb.revenue")}
          value={shortMoney(b.revenue_minor, cur, locale)}
          change={share === null ? null : t("fb.ofSales", { percent: pct(share) })}
          delta={revDelta === null ? null : { ...revDelta, percent: null }}
          line={b.by_day.map((d) => d.sales_minor - d.owed_minor)}
          color="#1b7a3a"
        />
        <FigureCard
          label={t("fb.toPay")}
          value={shortMoney(b.to_pay_minor, cur, locale)}
          change={t("fb.payouts", { count: b.to_pay_count })}
          delta={null}
          line={b.by_day.map((d) => d.owed_minor)}
          color="#2563eb"
          href="/finance?status=issued"
        />
        <FigureCard
          label={t("fb.cash")}
          value={shortMoney(b.cash.held_minor, cur, locale)}
          change={b.cash.over_hours > 0 ? t("fb.cashOver", { count: b.cash.over_hours, hours: b.cash.hours }) : t("fb.cashFine", { hours: b.cash.hours })}
          delta={{ percent: null, direction: b.cash.over_hours > 0 ? "down" : "flat", good: b.cash.over_hours > 0 ? false : null }}
          line={[]}
          color="#b3261e"
        />
      </div>

      <div className="grid items-start gap-3 lg:grid-cols-[minmax(0,1.15fr)_minmax(0,0.85fr)]">
        <div className="space-y-3">
          <section className={PANEL}>
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h2 className="m-0 text-base font-extrabold">{t("fb.chart")}</h2>
              <p className="m-0 flex items-center gap-3 text-xs text-ink-muted">
                <span className="inline-flex items-center gap-1.5">
                  <span aria-hidden="true" className="h-2.5 w-2.5 rounded-sm bg-[var(--tl-text)]" />
                  {t("fb.sales")}
                </span>
                <span className="inline-flex items-center gap-1.5">
                  <span aria-hidden="true" className="h-2.5 w-2.5 rounded-sm bg-[#ff9930]" />
                  {t("fb.owed")}
                </span>
              </p>
            </div>
            <DayBars days={b.by_day} labels={labels} sales={t("fb.sales")} owed={t("fb.owed")} />
          </section>

          <section className={`${PANEL} !px-0 !pb-1`}>
            <div className="overflow-x-auto">
              <table className="w-full text-[13px]">
                <thead>
                  <tr className="border-b border-line text-left text-xs text-ink-muted">
                    <th className="pb-2.5 pl-[18px] pr-3 font-semibold">{t("fb.run")}</th>
                    <th className="pb-2.5 pr-3 font-semibold">{t("fb.amount")}</th>
                    <th className="pb-2.5 pr-3 font-semibold">{t("fb.nextStatements")}</th>
                    <th className="pb-2.5 pr-3 font-semibold">{t("fb.status")}</th>
                    <th className="pb-2.5 pr-[18px]" />
                  </tr>
                </thead>
                <tbody>
                  {b.payout_runs.map((r) => (
                    <tr key={r.party} className="border-b border-line">
                      <td className="py-3 pl-[18px] pr-3">
                        <b className="block">{t(`fb.run_${r.party}` as MessageKey)}</b>
                        <span className="text-xs text-ink-muted">
                          {r.party === "fleet" ? t("fb.companies", { count: r.companies ?? 0 }) : r.party === "driver" ? t("fb.drivers", { count: r.statements }) : t("fb.statements", { count: r.statements })}
                        </span>
                      </td>
                      <td className="py-3 pr-3 font-bold tabular-nums">{money(r.amount_minor, cur)}</td>
                      <td className="py-3 pr-3">{nextRun}</td>
                      <td className="py-3 pr-3">
                        {r.statements > 0 ? <Dot className="bg-[var(--k-warn-bg)] text-[var(--k-warn-text)]">{t("fb.ready")}</Dot> : <Dot className="bg-[var(--k-neutral-bg)] text-[var(--k-neutral-text)]">{t("fb.nothing")}</Dot>}
                      </td>
                      <td className="py-3 pr-[18px] text-right">
                        <Link href="/finance?status=issued" className="tl-btn-quiet !h-9 !rounded-xl inline-flex items-center">
                          {t("fb.review")}
                        </Link>
                      </td>
                    </tr>
                  ))}
                  <tr>
                    <td className="py-3 pl-[18px] pr-3">
                      <b className="block">{t("fb.refundCharges")}</b>
                      <span className="text-xs text-ink-muted">{t("fb.items", { count: b.refund_charges.count })}</span>
                    </td>
                    <td className="py-3 pr-3 font-bold tabular-nums">{money(b.refund_charges.amount_minor, cur)}</td>
                    <td className="py-3 pr-3">{t("fb.withNext")}</td>
                    <td className="py-3 pr-3">
                      <Dot className="bg-[var(--k-neutral-bg)] text-[var(--k-neutral-text)]">{b.refund_charges.count > 0 ? t("fb.added") : t("fb.nothing")}</Dot>
                    </td>
                    <td className="py-3 pr-[18px] text-right">
                      <Link href="/refunds" className="tl-btn-quiet !h-9 !rounded-xl inline-flex items-center">
                        {t("fb.review")}
                      </Link>
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
          </section>
        </div>

        <section className={PANEL}>
          <div className="flex items-center justify-between gap-2">
            <h2 className="m-0 text-base font-extrabold">{t("fb.cashIn")}</h2>
            {b.cash.drivers > 0 && <Dot className={b.cash.over_hours > 0 ? STATE.failing! : STATE.some_failures!}>{t("fb.drivers", { count: b.cash.drivers })}</Dot>}
          </div>
          {b.cash.longest.length === 0 ? (
            <p className="m-0 mt-3 text-[13px] text-ink-muted">{t("fb.noCash")}</p>
          ) : (
            <ul className="m-0 mt-1 list-none p-0">
              {b.cash.longest.map((c, i) => {
                const old = c.since !== null && minutesSince(c.since) > b.cash.hours * 60;
                return (
                  <li key={c.driver_id ?? i} className="flex items-center gap-3 border-b border-line py-2.5 last:border-b-0">
                    <span aria-hidden="true" className="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-[var(--k-info-bg)] text-[11px] font-extrabold text-[var(--k-info-text)]">
                      {initials(c.name ?? "?")}
                    </span>
                    <span className="min-w-0 flex-1">
                      {c.driver_id ? (
                        <Link href={`/drivers/${c.driver_id}`} className="block truncate text-[13px] font-bold hover:underline">
                          {c.name ?? "—"}
                        </Link>
                      ) : (
                        <b className="block text-[13px]">{c.name ?? "—"}</b>
                      )}
                      {c.since && <span className="text-xs text-ink-muted">{t("fb.holding", { duration: heldFor(c.since)! })}</span>}
                    </span>
                    <b className={`text-[13px] tabular-nums ${old ? "text-[var(--k-bad-text)]" : ""}`}>{money(c.held_minor, cur)}</b>
                  </li>
                );
              })}
            </ul>
          )}

          <h3 className="m-0 mt-5 text-sm font-extrabold">{t("fb.providers")}</h3>
          <ul className="m-0 mt-1 list-none p-0">
            {b.providers.length === 0 && <li className="py-2 text-[13px] text-ink-muted">{t("fb.noProviders")}</li>}
            {b.providers.map((p) => (
              <li key={p.method} className="grid grid-cols-[1fr_auto_auto] items-center gap-4 border-b border-line py-2.5 text-[13px]">
                <b>{METHODS.includes(p.method) ? t(`fb.method_${p.method}` as MessageKey) : p.method}</b>
                <span className="tabular-nums">{shortMoney(p.amount_minor, cur, locale)}</span>
                <Dot className={STATE[p.state]!}>{t(p.state === "working" ? "fb.working" : p.state === "failing" ? "fb.failing" : "fb.someFailures")}</Dot>
              </li>
            ))}
            <li className="grid grid-cols-[1fr_auto] items-center gap-4 py-2.5 text-[13px]">
              <b>{t("fb.cashOrders")}</b>
              <span className="tabular-nums">{shortMoney(b.cash_today_minor, cur, locale)}</span>
            </li>
          </ul>
        </section>
      </div>
    </>
  );
}
