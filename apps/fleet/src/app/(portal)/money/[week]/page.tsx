import type { Metadata } from "next";
import { notFound, redirect } from "next/navigation";

import { Avatar, Kpi } from "@/components/kit";
import { DisagreeButton } from "@/components/statement-tools";
import { SetCrumbs } from "@/components/topbar";
import { api, ApiError } from "@/lib/api";
import { money, shortDate, weekRange } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import { currentFleet } from "@/lib/session";
import type { StatementDetail } from "@/lib/types";

export const metadata: Metadata = { title: "Statement" };

/** One weekly statement of the approved design: totals, the lines day by day, and each driver's part. */
export default async function StatementPage({ params }: { params: Promise<{ week: string }> }) {
  const me = await currentFleet();
  if (me.role === "dispatcher") redirect("/");
  const { week } = await params;
  if (!/^\d{4}-\d{2}-\d{2}$/.test(week)) notFound();
  const t = await getT();
  const locale = await getLocale();
  const tz = me.city.timezone ?? "Africa/Kinshasa";

  let s: StatementDetail;
  try {
    s = await api<StatementDetail>(`/fleet/statements/${week}`);
  } catch (error) {
    if (error instanceof ApiError && error.status === 404) notFound();
    throw error;
  }
  const range = weekRange(s.period_start, s.period_end, locale, tz);
  const perDelivery = s.deliveries > 0 ? Math.round(s.fees_minor / s.deliveries) : 0;
  const cashTaken = Math.max(0, s.fees_minor + s.refunds_minor + (s.lines.filter((l) => l.kind === "bonus").reduce((n, l) => n + l.amount_minor, 0)) - s.net_minor);
  const reason = (code: string | null) => {
    if (!code) return "";
    const known = ["never_delivered", "late", "missing_items", "damaged", "goodwill", "covered_slot", "carried_forward"];
    const key = known.find((k) => code.startsWith(k));
    return key ? t(`statement.reason.${key}` as Parameters<typeof t>[0]) : code.replaceAll("_", " ");
  };

  return (
    <main className="main">
      <SetCrumbs crumbs={[{ label: t("statement.crumb", { range }) }]} />
      <header className="page-head">
        <div className="min-w-0 flex-1">
          <h1>{t("statement.title", { range })}</h1>
          <p>
            {s.status === "paid" && s.paid_at
              ? t("statement.paidOn", { date: shortDate(s.paid_at, locale, tz) }) + (s.payment_reference ? ` · ${t("statement.reference", { reference: s.payment_reference })}` : "")
              : t("statement.notPaid")}
          </p>
        </div>
        <a className="btn-quiet h40" href={`/statements/${week}/download?format=pdf`}>
          {t("statement.downloadPdf")}
        </a>
        <a className="btn-ink" href={`/statements/${week}/download?format=csv`}>
          {t("statement.downloadCsv")}
        </a>
      </header>

      <div className="kpis">
        <Kpi label={t("money.deliveries")} value={String(s.deliveries)} />
        <Kpi label={t("money.feesEarned")} value={money(s.fees_minor, s.currency)} note={s.deliveries > 0 ? t("statement.perDelivery", { amount: money(perDelivery, s.currency) }) : null} trend="up" />
        <Kpi label={t("statement.refundsCharged")} value={money(Math.abs(s.refunds_minor), s.currency)} note={s.refunds_count > 0 ? t("statement.ordersCount", { count: s.refunds_count }) : null} trend={s.refunds_count > 0 ? "down" : null} />
        <Kpi dark label={t("statement.youGot")} value={money(s.net_minor, s.currency)} note={s.status === "paid" && s.paid_at ? t("money.paidOn", { date: shortDate(s.paid_at, locale, tz) }) : t("money.status.issued")} trend="up" />
      </div>

      <div className="grid items-start gap-4 xl:grid-cols-[minmax(0,1.5fr)_minmax(0,1fr)]">
        <section className="panel panel-pad">
          <h2 className="panel-title mb-1">{t("statement.lines")}</h2>
          {s.lines.length === 0 && <p className="m-0 text-[13px] text-[var(--kit-muted)]">{t("statement.noLines")}</p>}
          {s.lines.map((l, i) => (
            <div key={`${l.day}-${l.kind}-${i}`} className="flex items-center gap-3 border-t border-[var(--kit-row)] py-2.5 text-[13px] first:border-t-0">
              <span className="num w-[70px] shrink-0 text-[var(--kit-muted)]">{shortDate(`${l.day}T12:00:00Z`, locale, "UTC")}</span>
              <span className="min-w-0 flex-1">
                {l.kind === "fees" ? t("statement.feesLine", { count: l.count }) : `${l.kind === "refund" ? t("statement.refund") : t("statement.bonus")} · ${[l.order_reference, reason(l.reason)].filter(Boolean).join(" ")}`}
                {l.kind === "refund" && (
                  <>
                    {" · "}
                    <DisagreeButton week={week} line={`${l.order_reference ?? ""} ${reason(l.reason)}`.trim()} />
                  </>
                )}
              </span>
              <span className={`num font-extrabold ${l.amount_minor < 0 ? "text-[var(--pill-red)]" : "text-[var(--strong)]"}`}>{money(l.amount_minor, s.currency)}</span>
            </div>
          ))}
          {/* Cash the drivers kept from cash orders is taken off what is paid.
              Without this line "fees 4 500 FC" and "you got 0 FC" did not add up. */}
          {cashTaken > 0 && (
            <div className="flex items-center gap-3 border-t border-[var(--kit-row)] py-2.5 text-[13px]">
              <span className="w-[70px] shrink-0" />
              <span className="min-w-0 flex-1">{t("statement.cashTakenOff")}</span>
              <span className="num font-extrabold text-[var(--pill-red)]">{money(-cashTaken, s.currency)}</span>
            </div>
          )}
          <div className="flex items-center gap-3 border-t border-[var(--kit-row)] py-2.5 text-[13px] font-extrabold">
            <span className="w-[70px] shrink-0" />
            <span className="min-w-0 flex-1">{t("statement.youGot")}</span>
            <span className="num text-[var(--strong)]">{money(s.net_minor, s.currency)}</span>
          </div>
          <div className="mt-3 flex items-center gap-2">
            <span className="flex-1 text-[12px] text-[var(--kit-muted)]">{t("money.refundNote")}</span>
            <DisagreeButton week={week} line={null} />
          </div>
        </section>
        <section className="panel panel-pad">
          <h2 className="panel-title mb-1">{t("statement.byDriver")}</h2>
          {s.by_driver.map((d) => (
            <div key={d.driver_id ?? d.name} className="flex items-center gap-3 border-t border-[var(--kit-row)] py-2.5 first:border-t-0">
              <Avatar name={d.name} size={30} />
              <span className="min-w-0 flex-1 truncate text-[13px] font-bold text-[var(--strong)]">{d.name}</span>
              <span className="num text-[12px] text-[var(--kit-muted)]">{t("money.deliveriesCount", { count: d.deliveries })}</span>
              <span className="num w-[120px] text-right text-[13px] font-extrabold text-[var(--strong)]">{money(d.net_minor, s.currency)}</span>
            </div>
          ))}
        </section>
      </div>
    </main>
  );
}
