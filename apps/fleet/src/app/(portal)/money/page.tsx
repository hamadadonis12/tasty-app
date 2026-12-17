import type { Metadata } from "next";
import { redirect } from "next/navigation";

import { api } from "@/lib/api";
import { money, shortDate } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/messages";
import { currentFleet } from "@/lib/session";
import type { Money } from "@/lib/types";

export const metadata: Metadata = { title: "Cash and payouts" };

const STATUS_BADGE = { paid: "badge-mint", issued: "badge-amber", part_paid: "badge-amber" } as const;

/** The fleet's payouts and the cash it and its drivers hold (owners only). */
export default async function MoneyPage() {
  const me = await currentFleet();
  if (me.role !== "owner") redirect("/");

  const t = await getT();
  const locale = await getLocale();
  const tz = me.city.timezone ?? "Africa/Kinshasa";
  const data = await api<Money>("/fleet/money");
  const main = data.next_payout.find((p) => p.currency === data.currency) ?? data.next_payout[0];
  const others = data.next_payout.filter((p) => p !== main && (p.estimate_minor !== 0 || p.cash_held_minor !== 0));
  const limit = data.cash_by_driver.find((c) => c.limit_minor !== null)?.limit_minor ?? null;
  const most = Math.max(1, ...data.cash_by_driver.map((c) => c.held_minor));

  return (
    <div className="page flex flex-col gap-6">
      <h1 className="display m-0 text-[30px] text-strong">{t("money.title")}</h1>

      <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1.1fr)_minmax(0,1fr)]">
        <section className="card flex flex-col gap-5 p-6" aria-labelledby="next-title">
          <div>
            <h2 id="next-title" className="m-0 text-[13px] font-medium text-ink-2">
              {t("money.next")}
            </h2>
            {main && (
              <div className="display num mt-1 text-[44px] leading-none" style={{ color: main.estimate_minor < 0 ? "var(--tomato)" : "var(--saffron)" }}>
                {money(main.estimate_minor, main.currency)}
              </div>
            )}
            <p className="mt-2 mb-0 text-[13px] text-ink-3">{t("money.estimate", { date: shortDate(data.next_statement_at, locale, tz) })}</p>
            {main && main.estimate_minor < 0 && <p className="notice notice-error mt-3 mb-0">{t("money.owes")}</p>}
          </div>
          {main && (
            <dl className="num m-0 flex flex-col gap-2.5 border-t border-line pt-4 text-[14px]">
              <Line label={t("money.deliveries")} value={money(main.deliveries_minor, main.currency)} />
              <Line label={t("money.tips")} value={money(main.tips_minor, main.currency)} />
              <Line label={t("money.cashHeld")} value={`−${money(main.cash_held_minor, main.currency)}`} muted />
            </dl>
          )}
          {others.map((p) => (
            <p key={p.currency} className="num m-0 text-[13px] text-ink-2">
              {p.currency}: {money(p.estimate_minor, p.currency)}
            </p>
          ))}
        </section>

        <section className="card flex flex-col gap-4 p-6" aria-labelledby="fleet-cash-title">
          <h2 id="fleet-cash-title" className="m-0 text-[13px] font-medium text-ink-2">
            {t("money.fleetCash")}
          </h2>
          <div className="display num text-[32px] text-strong">
            {data.fleet_holds.length === 0 ? money(0, data.currency) : data.fleet_holds.map((h) => money(h.held_minor, h.currency)).join(" · ")}
          </div>
          <p className="m-0 text-[13px] text-ink-3">{t("money.fleetCashNote")}</p>
          {data.fleet_cash_recent.length > 0 && (
            <ul className="num m-0 flex list-none flex-col gap-2 border-t border-line p-0 pt-3 text-[13px]">
              {data.fleet_cash_recent.slice(0, 6).map((e, i) => (
                <li key={i} className="flex justify-between gap-3">
                  <span className="text-ink-2">
                    {shortDate(e.occurred_at, locale, tz)} · {e.kind === "received" ? t("money.received", { name: e.by ?? "" }) : t("money.handedIn")}
                  </span>
                  <span style={{ color: e.amount_minor < 0 ? "var(--mint)" : "var(--strong)" }}>{money(e.amount_minor, e.currency)}</span>
                </li>
              ))}
            </ul>
          )}
        </section>
      </div>

      <section className="card p-6" aria-labelledby="drivers-cash-title">
        <div className="mb-4 flex flex-wrap items-baseline gap-3">
          <h2 id="drivers-cash-title" className="display m-0 text-[17px] text-strong">
            {t("money.driversCash")}
          </h2>
          {limit !== null && <span className="num text-[13px] text-ink-3">{t("money.limitNote", { amount: money(limit, data.currency) })}</span>}
        </div>
        {data.cash_by_driver.length === 0 ? (
          <p className="m-0 text-[13px] text-ink-3">{t("money.noDriverCash")}</p>
        ) : (
          <ul className="m-0 grid list-none gap-x-8 gap-y-3 p-0 md:grid-cols-2">
            {data.cash_by_driver.map((c) => {
              // Against the city's limit when there is one, else against the most anyone holds.
              const pct = Math.min(100, Math.round((c.held_minor * 100) / (c.limit_minor ?? most)));
              const colour = c.level === "over" ? "var(--tomato)" : c.level === "warning" ? "var(--amber)" : c.limit_minor === null ? "var(--ink-3)" : "var(--mint)";
              return (
                <li key={c.driver_id} className="flex flex-col gap-1.5">
                  <div className="num flex justify-between text-[13px]">
                    <span className="font-medium">{c.name}</span>
                    <span style={{ color: c.level === "over" ? "var(--tomato)" : undefined }}>{money(c.held_minor, c.currency)}</span>
                  </div>
                  <div className="h-1.5 overflow-hidden rounded-full bg-track">
                    <div className="h-full rounded-full" style={{ width: `${pct}%`, background: colour }} />
                  </div>
                </li>
              );
            })}
          </ul>
        )}
      </section>

      <section className="card overflow-hidden" aria-labelledby="statements-title">
        <h2 id="statements-title" className="display m-0 px-6 pt-6 pb-3 text-[17px] text-strong">
          {t("money.statements")}
        </h2>
        {data.statements.length === 0 ? (
          <p className="m-0 px-6 pb-6 text-[13px] text-ink-3">{t("money.noStatements")}</p>
        ) : (
          <div className="table-wrap">
            <table className="table" style={{ minWidth: 640 }}>
              <thead>
                <tr>
                  <th scope="col">{t("money.colWeek")}</th>
                  <th scope="col" className="text-right">
                    {t("money.colDrivers")}
                  </th>
                  <th scope="col" className="text-right">
                    {t("money.colEarned")}
                  </th>
                  <th scope="col" className="text-right">
                    {t("money.colNet")}
                  </th>
                  <th scope="col">{t("money.colStatus")}</th>
                </tr>
              </thead>
              <tbody className="num">
                {data.statements.map((s) => (
                  <tr key={`${s.period_start}-${s.currency}`}>
                    <td>
                      {shortDate(s.period_start, locale, tz)} – {shortDate(s.period_end, locale, tz)}
                    </td>
                    <td className="text-right">{s.drivers}</td>
                    <td className="text-right">{money(s.gross_minor, s.currency)}</td>
                    <td className="text-right font-semibold text-strong">{money(s.net_minor, s.currency)}</td>
                    <td>
                      <span className={`badge ${STATUS_BADGE[s.status]}`}>{t(`money.status.${s.status}` as MessageKey)}</span>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
    </div>
  );
}

function Line({ label, value, muted }: { label: string; value: string; muted?: boolean }) {
  return (
    <div className="flex justify-between">
      <dt className="text-ink-2">{label}</dt>
      <dd className={`m-0 ${muted ? "text-ink-2" : "font-semibold text-strong"}`}>{value}</dd>
    </div>
  );
}
