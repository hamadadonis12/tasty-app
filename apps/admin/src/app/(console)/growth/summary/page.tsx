import Link from "next/link";

import { FigureCard } from "@/components/figure-card";
import { LoadFailure } from "@/components/load-failure";
import { PageHeader } from "@/components/page";
import { Dot } from "@/components/restaurant-head";
import { ApiError, api, money } from "@/lib/api";
import { BUSINESS_TIME_ZONE, intlTag, shortDateTime, shortMoney } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";

export const dynamic = "force-dynamic";

const VIEWS = ["live", "scheduled", "ended"] as const;
type View = (typeof VIEWS)[number];

type Code = {
  id: string;
  code: string;
  kind: "percent" | "fixed" | string;
  percent: number | null;
  amount_minor: number | null;
  max_discount_minor: number | null;
  min_subtotal_minor: number | null;
  first_order_only: boolean;
  restaurant: string | null;
  starts_at: string | null;
  ends_at: string | null;
  funded_by: "platform" | "restaurant" | "shared" | string;
  restaurant_share_percent: number | null;
  uses: number;
  sales_minor: number;
};
type Board = {
  currency: string;
  today: { promo_share_percent: number | null; promo_cost_minor: number; promo_cost_share_percent: number | null; new_customers: number; came_back_percent: number | null; came_back_of: number };
  lines: { promo_share: number[]; promo_cost: number[]; new_customers: number[] };
  codes_view: View;
  code_counts: Record<View, number>;
  codes: Code[];
  offers_to_approve: number;
  banners: { id: string; title: string; code: string | null; live: boolean; ends_at: string | null; position: number }[];
  messages: { id: string; name: string; sent_at: string; recurring: boolean; people: number; opened_percent: number | null; ordered_percent: number | null }[];
};

function isBoard(x: unknown): x is Board {
  const b = x as Board | null;
  return !!b && typeof b === "object" && !!b.today && !!b.lines && Array.isArray(b.codes) && Array.isArray(b.banners) && Array.isArray(b.messages);
}

const PANEL = "rounded-2xl border bg-surface p-[18px]";

/**
 * Growth and offers, as the portal redesign draws it (Dec 2026): today's
 * share of orders with a promo, what promos cost, new customers and how
 * many of last month's came back; the promo codes; the home banners; the
 * last messages to customers. Referrals, vouchers, ads and the rest stay as
 * the hub's other tabs.
 */
export default async function GrowthSummaryPage({ searchParams }: { searchParams: Promise<{ codes?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const asked = (await searchParams).codes;
  const view: View = VIEWS.find((v) => v === asked) ?? "live";

  let b: Board;
  try {
    const answer = await api<unknown>(`/admin/growth/board${view === "live" ? "" : `?codes=${view}`}`);
    if (!isBoard(answer)) throw new Error("unexpected answer");
    b = answer;
  } catch (error) {
    return <LoadFailure what={t("gb.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const tag = intlTag(locale);
  const cur = b.currency;
  const pct = (n: number | null) => (n === null ? "—" : `${new Intl.NumberFormat(tag, { maximumFractionDigits: 1 }).format(n)}%`);
  const date = (iso: string) => new Intl.DateTimeFormat(tag, { day: "numeric", month: "short", timeZone: BUSINESS_TIME_ZONE }).format(new Date(iso));
  const offer = (c: Code) => {
    const base =
      c.kind === "percent" && c.percent !== null
        ? c.max_discount_minor
          ? t("gb.offMax", { percent: c.percent, max: money(c.max_discount_minor, cur) })
          : t("gb.off", { percent: c.percent })
        : t("gb.amountOff", { amount: money(c.amount_minor ?? 0, cur) });
    const extra = [c.min_subtotal_minor ? t("gb.over", { amount: money(c.min_subtotal_minor, cur) }) : null, c.first_order_only ? t("gb.firstOnly") : null].filter(Boolean);
    return extra.length ? `${base}, ${extra.join(", ")}` : base;
  };
  const who = (c: Code) =>
    c.funded_by === "shared" && c.restaurant_share_percent !== null
      ? t("gb.pays_shared", { a: 100 - c.restaurant_share_percent, b: c.restaurant_share_percent })
      : ["platform", "restaurant"].includes(c.funded_by)
        ? t(`gb.pays_${c.funded_by}` as MessageKey)
        : c.funded_by;

  return (
    <>
      <PageHeader
        title={t("gb.title")}
        description={t("gb.desc")}
        actions={
          <>
            <Link href="/offers" className="tl-btn-quiet !h-10 !rounded-xl inline-flex items-center gap-1.5">
              {t("gb.toApprove")} <span className="tabular-nums">{b.offers_to_approve}</span>
            </Link>
            <Link href="/vouchers#new-code" className="inline-flex h-10 items-center rounded-xl bg-[var(--kit-dark)] px-4 text-[13px] font-bold text-white hover:opacity-90">
              {t("gb.newCode")}
            </Link>
          </>
        }
      />

      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
        <FigureCard dark label={t("gb.promoShare")} value={pct(b.today.promo_share_percent)} change={t("gb.ofToday")} delta={null} line={b.lines.promo_share} color="#f08a24" />
        <FigureCard
          label={t("gb.promoCost")}
          value={shortMoney(b.today.promo_cost_minor, cur, locale)}
          change={b.today.promo_cost_share_percent === null ? null : t("gb.ofSales", { percent: pct(b.today.promo_cost_share_percent).replace("%", "") })}
          delta={null}
          line={b.lines.promo_cost}
          color="#b3261e"
        />
        <FigureCard
          label={t("gb.newCustomers")}
          value={new Intl.NumberFormat(tag).format(b.today.new_customers)}
          change={t("gb.firstOrder")}
          delta={null}
          line={b.lines.new_customers}
          color="#1b7a3a"
        />
        <FigureCard
          label={t("gb.cameBack")}
          value={pct(b.today.came_back_percent)}
          change={t("gb.ofLastMonth", { count: b.today.came_back_of, n: new Intl.NumberFormat(tag).format(b.today.came_back_of) })}
          delta={null}
          line={[]}
          color="#2563eb"
        />
      </div>

      <div className="grid items-start gap-3 lg:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
        <section className={`${PANEL} !px-0`}>
          <div className="flex flex-wrap items-center justify-between gap-3 px-[18px]">
            <h2 className="m-0 text-base font-extrabold">{t("gb.codes")}</h2>
            <nav aria-label={t("gb.codes")} className="tl-seg">
              {VIEWS.map((v) => (
                <Link key={v} href={v === "live" ? "/growth/summary" : `/growth/summary?codes=${v}`} aria-current={v === view ? "page" : undefined}>
                  {t(`gb.${v}` as MessageKey)} <span className="tabular-nums">{b.code_counts[v] ?? 0}</span>
                </Link>
              ))}
            </nav>
          </div>
          {b.codes.length === 0 ? (
            <p className="m-0 mt-4 px-[18px] text-[13px] text-ink-muted">{t("gb.noCodes")}</p>
          ) : (
            <div className="mt-3 overflow-x-auto">
              <table className="w-full text-[13px]">
                <thead>
                  <tr className="border-b border-line text-left text-xs text-ink-muted">
                    <th className="py-2.5 pl-[18px] pr-3 font-semibold">{t("gb.colCode")}</th>
                    <th className="py-2.5 pr-3 font-semibold">{t("gb.colOffer")}</th>
                    <th className="py-2.5 pr-3 font-semibold">{t("gb.colStatus")}</th>
                    <th className="py-2.5 pr-3 font-semibold">{t("gb.colUsed")}</th>
                    <th className="py-2.5 pr-3 font-semibold">{t("gb.colSales")}</th>
                    <th className="py-2.5 pr-[18px] font-semibold">{t("gb.colWho")}</th>
                  </tr>
                </thead>
                <tbody>
                  {b.codes.map((c) => (
                    <tr key={c.id} className="border-b border-line last:border-b-0">
                      <td className="py-3 pl-[18px] pr-3">
                        <span className="inline-block rounded-lg border border-dashed border-line-strong px-2 py-0.5 font-mono text-[13px] font-bold uppercase">{c.code}</span>
                      </td>
                      <td className="py-3 pr-3">
                        <b className="block">{offer(c)}</b>
                        <span className="text-xs text-ink-muted">
                          {c.restaurant ? t("gb.only", { name: c.restaurant }) : t("gb.allRestaurants")}
                          {c.ends_at ? ` · ${t("gb.until", { date: date(c.ends_at) })}` : ""}
                        </span>
                      </td>
                      <td className="py-3 pr-3">
                        {view === "live" ? (
                          <Dot className="bg-[var(--k-good-bg)] text-[var(--k-good-text)]">{t("gb.live")}</Dot>
                        ) : view === "scheduled" ? (
                          <Dot className="bg-[var(--k-neutral-bg)] text-[var(--k-neutral-text)]">{c.starts_at ? t("gb.startsOn", { date: date(c.starts_at) }) : t("gb.scheduled")}</Dot>
                        ) : (
                          <Dot className="bg-[var(--k-neutral-bg)] text-[var(--k-neutral-text)]">{t("gb.ended")}</Dot>
                        )}
                      </td>
                      <td className="py-3 pr-3 tabular-nums">{c.uses > 0 ? new Intl.NumberFormat(tag).format(c.uses) : "—"}</td>
                      <td className="py-3 pr-3 font-bold tabular-nums">{c.sales_minor > 0 ? shortMoney(c.sales_minor, cur, locale) : "—"}</td>
                      <td className="py-3 pr-[18px]">{who(c)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </section>

        <div className="space-y-3">
          <section className={PANEL}>
            <div className="flex items-center justify-between gap-2">
              <h2 className="m-0 text-base font-extrabold">{t("gb.banners")}</h2>
              <Link href="/ads" className="text-[13px] font-bold hover:underline">
                {t("gb.editOrder")}
              </Link>
            </div>
            {b.banners.length === 0 ? (
              <p className="m-0 mt-3 text-[13px] text-ink-muted">{t("gb.noBanners")}</p>
            ) : (
              <ul className="m-0 mt-3 list-none space-y-2 p-0">
                {b.banners.map((banner, i) => (
                  <li key={banner.id} className="relative overflow-hidden rounded-2xl bg-gradient-to-br from-[#141414] to-[#2a1d12] px-4 py-5 text-white">
                    <span aria-hidden="true" className="absolute -bottom-10 -right-6 h-32 w-32 rounded-full bg-[#ff9930] opacity-90" />
                    <p className="relative m-0 text-[11px] font-bold text-[#ffb366]">
                      {t("gb.bannerN", { n: i + 1, state: banner.live ? t("gb.bannerLive") : t("gb.bannerSoon") })}
                    </p>
                    <p className="relative m-0 mt-0.5 max-w-[75%] text-lg font-extrabold leading-tight">{banner.title}</p>
                    <p className="relative m-0 mt-0.5 text-xs text-[#e8ddd2]">
                      {[banner.code ? t("gb.codeUntil", { code: banner.code }) : null, banner.ends_at ? t("gb.until", { date: date(banner.ends_at) }) : null].filter(Boolean).join(" · ")}
                    </p>
                  </li>
                ))}
              </ul>
            )}
          </section>

          <section className={PANEL}>
            <div className="flex items-center justify-between gap-2">
              <h2 className="m-0 text-base font-extrabold">{t("gb.messages")}</h2>
              <Link href="/marketing" className="tl-btn-quiet !h-9 !rounded-xl inline-flex items-center">
                {t("gb.newMessage")}
              </Link>
            </div>
            {b.messages.length === 0 ? (
              <p className="m-0 mt-3 text-[13px] text-ink-muted">{t("gb.noMessages")}</p>
            ) : (
              <>
                <ul className="m-0 mt-2 list-none p-0">
                  {b.messages.map((m) => (
                    <li key={m.id} className="flex items-start justify-between gap-3 border-b border-line py-2.5 last:border-b-0">
                      <span className="min-w-0">
                        <Link href={`/marketing/${m.id}`} className="block truncate text-[13px] font-bold hover:underline">
                          {m.name}
                        </Link>
                        <span className="text-xs text-ink-muted">
                          {[
                            m.recurring ? t("gb.runs") : t("gb.sent", { when: shortDateTime(m.sent_at, locale) }),
                            t("gb.people", { count: m.people }),
                            m.opened_percent === null ? null : t("gb.opened", { percent: pct(m.opened_percent).replace("%", "") }),
                          ]
                            .filter(Boolean)
                            .join(" · ")}
                        </span>
                      </span>
                      {m.ordered_percent !== null && <b className="shrink-0 text-[13px] text-[var(--k-good-strong)]">{t("gb.ordered", { percent: pct(m.ordered_percent).replace("%", "") })}</b>}
                    </li>
                  ))}
                </ul>
                <p className="m-0 mt-2 text-xs text-ink-muted">{t("gb.orderedNote")}</p>
              </>
            )}
          </section>
        </div>
      </div>
    </>
  );
}
