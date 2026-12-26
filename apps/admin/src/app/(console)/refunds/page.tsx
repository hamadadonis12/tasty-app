import Link from "next/link";

import { LoadFailure } from "@/components/load-failure";
import { Popover } from "@/components/menus";
import { Sparkline } from "@/components/overview-charts";
import { PageHeader } from "@/components/page";
import { RefundActions } from "@/components/refund-actions";
import { ApiError, api, money } from "@/lib/api";
import { waitLength } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";
import { runningTotal } from "@/lib/overview";

export const dynamic = "force-dynamic";

const STATUSES = ["approval", "provider", "failed", "refunded", "refused"] as const;
type Status = (typeof STATUSES)[number];
const PAYERS = ["tastylife", "restaurant", "driver"] as const;
const DAYS = ["today", "week"] as const;

type RefundRow = {
  kind: "payment" | "request";
  id: string;
  order_id: string | null;
  order_reference: string | null;
  customer: string | null;
  reason_code: string | null;
  reason: string | null;
  who_pays: "tastylife" | "restaurant" | "driver";
  payer_name: string | null;
  amount_minor: number;
  currency: string;
  sent_to: string | null;
  status: Status;
  failure_reason: string | null;
  refunded_at: string | null;
  age_minutes: number;
  settle_by_hand: boolean;
  mine: boolean;
  requested_by?: string | null;
};

type Refunds = {
  summary: {
    waiting: { count: number; yours: number; oldest_minutes: number | null };
    refunded_today: { count: number; amount_minor: number };
    restaurant_share_percent: number | null;
    failed: number;
    by_hour?: { asked: number[]; refunded_minor: number[]; failed: number[] };
    pipeline: { asked: number; approval: number; provider: number; failed: number; refunded: number };
  };
  counts: Record<"all" | Status, number>;
  rows: RefundRow[];
};

const PILL: Record<Status, string> = {
  approval: "bg-[var(--k-warn-bg)] text-[var(--k-warn-text)]",
  provider: "bg-[var(--k-info-bg)] text-[var(--k-info-text)]",
  failed: "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]",
  refunded: "bg-[var(--k-good-bg)] text-[var(--k-good-text)]",
  refused: "bg-[var(--k-neutral-bg)] text-[var(--k-neutral-text)]",
};

/**
 * Refunds, as the portal redesign draws them (Dec 2026): one place for every
 * refund - who asked, who pays, and where the money is. Cancels above the
 * limit wait here for a second administrator; refunds the provider refused
 * are settled by hand here.
 */
export default async function RefundsPage({ searchParams }: { searchParams: Promise<{ status?: string; filter?: string; who_pays?: string; day?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const asked = await searchParams;
  // Old links (?filter=approval / refund_failed / refund_due) still land in the right list.
  const legacy: Record<string, Status> = { approval: "approval", refund_failed: "failed", refund_due: "provider" };
  const status = STATUSES.find((s) => s === asked.status) ?? (asked.filter ? legacy[asked.filter] : undefined);
  const whoPays = PAYERS.find((p) => p === asked.who_pays);
  const day = DAYS.find((d) => d === asked.day);

  const query = new URLSearchParams();
  if (status) query.set("status", status);
  if (whoPays) query.set("who_pays", whoPays);
  if (day) query.set("day", day);

  let data: Refunds;
  try {
    data = await api<Refunds>(`/admin/refunds${query.size ? `?${query}` : ""}`);
  } catch (error) {
    return <LoadFailure what={t("nav.refunds")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }
  const s = data.summary;
  const currency = data.rows[0]?.currency ?? "CDF";

  const link = (change: { status?: Status | null; who_pays?: string | null; day?: string | null }) => {
    const next = new URLSearchParams();
    const merged = { status: status ?? null, who_pays: whoPays ?? null, day: day ?? null, ...change };
    for (const [k, v] of Object.entries(merged)) if (v) next.set(k, v);
    return `/refunds${next.size ? `?${next}` : ""}`;
  };
  const menu = (label: string, on: boolean, options: { label: string; href: string; on: boolean }[]) => (
    <Popover label={label} width="w-56" buttonClassName={`tl-btn-quiet !h-10 !rounded-xl ${on ? "!border-ink" : ""}`} button={<>{label} <span aria-hidden="true">▾</span></>}>
      <ul className="m-0 list-none p-0">
        {options.map((o) => (
          <li key={o.href}>
            <Link href={o.href} className={`flex min-h-9 items-center rounded-[10px] px-2.5 text-[13px] hover:bg-muted ${o.on ? "font-extrabold" : "font-medium"}`}>
              <span className="flex-1">{o.label}</span>
              {o.on && <span aria-hidden="true">✓</span>}
            </Link>
          </li>
        ))}
      </ul>
    </Popover>
  );
  const payerLabel = (r: RefundRow) => r.payer_name ?? t(`refunds.payer_${r.who_pays}` as MessageKey);
  const methodLabel = (m: string | null) => (m ? (["mpesa", "orange_money", "airtel_money", "cash"].includes(m) ? t(`pay.${m}` as MessageKey) : m) : "—");
  const reasonLabel = (r: RefundRow) =>
    r.reason_code && ["operations", "item_unavailable", "kitchen_closed", "too_busy", "customer_asked", "no_driver"].includes(r.reason_code)
      ? t(`cancel.reason.${r.reason_code}` as MessageKey)
      : (r.reason ?? "—");

  return (
    <>
      <PageHeader
        title={t("nav.refunds")}
        description={t("refunds.designDesc")}
        actions={
          <>
          <Popover label={t("refunds.rules")} width="w-80" buttonClassName="tl-btn-quiet !h-10 !rounded-xl" button={t("refunds.rules")}>
            <div className="space-y-2 p-2 text-[13px]">
              <p className="m-0">{t("refunds.ruleApproval")}</p>
              <p className="m-0">{t("refunds.ruleRetry")}</p>
              <p className="m-0">{t("refunds.ruleWhoPays")}</p>
            </div>
          </Popover>
          <a href={`/downloads/refunds${query.size ? `?${query}` : ""}`} className="inline-flex h-10 items-center rounded-xl bg-primary px-3.5 text-[13px] font-bold text-on-primary hover:bg-primary-hover">
            {t("orders.downloadCsv")}
          </a>
          </>
        }
      />

      <section aria-label={t("home.kpis")} className="grid grid-cols-1 gap-3.5 sm:grid-cols-2 xl:grid-cols-4">
        <Figure
          dark
          href={link({ status: "approval" })}
          label={t("refunds.kpiWaiting")}
          value={String(s.waiting.yours)}
          note={s.waiting.oldest_minutes !== null ? t("refunds.oldest", { duration: waitLength(s.waiting.oldest_minutes, locale) }) : t("refunds.nothingWaiting")}
          tone={s.waiting.count > 0 ? "bad" : "neutral"}
          line={runningTotal(s.by_hour?.asked ?? [])}
          color="#ff9930"
        />
        <Figure
          label={t("refunds.kpiRefundedToday")}
          value={money(s.refunded_today.amount_minor, currency)}
          note={t("refunds.countRefunds", { count: s.refunded_today.count })}
          tone="good"
          line={runningTotal(s.by_hour?.refunded_minor ?? [])}
          color="#2da44e"
        />
        <Figure
          label={t("refunds.kpiRestaurants")}
          value={s.restaurant_share_percent === null ? "—" : `${s.restaurant_share_percent}%`}
          note={t("refunds.ofToday")}
          tone="neutral"
          line={[]}
          color="#2f6fc4"
        />
        <Figure
          href={link({ status: "failed" })}
          label={t("refunds.kpiFailed")}
          value={String(s.failed)}
          note={s.failed > 0 ? t("refunds.settleByHandNote") : t("refunds.nothingFailed")}
          tone={s.failed > 0 ? "bad" : "neutral"}
          line={s.by_hour?.failed ?? []}
          color="#b3261e"
        />
      </section>

      {/* Where today's refunds stand, step by step. */}
      <ol className="grid list-none grid-cols-2 gap-3 rounded-2xl border bg-surface px-[18px] py-3.5 sm:grid-cols-3 lg:grid-cols-5">
        {(
          [
            ["asked", s.pipeline.asked, "bg-[var(--kit-dark)] text-white"],
            ["approval", s.pipeline.approval, "bg-[#ff9930] text-[#141414]"],
            ["provider", s.pipeline.provider, "bg-[#2f6fc4] text-white"],
            ["failed", s.pipeline.failed, "bg-[#b3261e] text-white"],
            ["refunded", s.pipeline.refunded, "bg-[#2da44e] text-white"],
          ] as const
        ).map(([key, n, look]) => (
          <li key={key} className="flex items-center gap-3">
            <span className={`inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full text-[13px] font-extrabold tabular-nums ${look}`}>{n}</span>
            <span className="min-w-0">
              <span className="block text-[13px] font-bold">{t(`refunds.step_${key}` as MessageKey)}</span>
              <span className="block truncate text-xs text-ink-muted">{t(`refunds.stepHint_${key}` as MessageKey)}</span>
            </span>
          </li>
        ))}
      </ol>

      <div className="flex flex-wrap items-center gap-2.5">
        <nav className="tl-seg max-w-full overflow-x-auto" aria-label={t("refunds.which")}>
          <Link href={link({ status: null })} aria-current={status ? undefined : "page"}>
            {t("orders.view_all")} <span className="tabular-nums">{data.counts.all}</span>
          </Link>
          {STATUSES.map((st) => (
            <Link key={st} href={link({ status: st })} aria-current={status === st ? "page" : undefined}>
              {t(`refunds.tab_${st}` as MessageKey)} <span className="tabular-nums">{data.counts[st]}</span>
            </Link>
          ))}
        </nav>
        <div className="flex-1" />
        {menu(whoPays ? t(`refunds.payer_${whoPays}` as MessageKey) : t("refunds.whoPays"), Boolean(whoPays), [
          { label: t("refunds.anyPayer"), href: link({ who_pays: null }), on: !whoPays },
          ...PAYERS.map((p) => ({ label: t(`refunds.payer_${p}` as MessageKey), href: link({ who_pays: p }), on: whoPays === p })),
        ])}
        {menu(day ? t(`orders.day_${day}` as MessageKey) : t("orders.anyDay"), Boolean(day), [
          { label: t("orders.anyDay"), href: link({ day: null }), on: !day },
          ...DAYS.map((d) => ({ label: t(`orders.day_${d}` as MessageKey), href: link({ day: d }), on: day === d })),
        ])}
      </div>

      <section className="overflow-hidden rounded-2xl border bg-surface">
        {data.rows.length === 0 ? (
          <p className="m-0 px-5 py-10 text-center text-[13px] text-ink-muted">{t("ops.noPaymentsOwedBack")}</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[980px] border-collapse text-[13px]">
              <thead>
                <tr className="text-left text-xs font-semibold text-ink-muted">
                  {["refunds.colOrder", "refunds.colCustomer", "refunds.colReason", "refunds.whoPays", "refunds.colAmount", "refunds.colSentTo", "refunds.colStatus", "refunds.colAge"].map((k) => (
                    <th key={k} className="px-3.5 py-3 font-semibold">
                      {t(k as MessageKey)}
                    </th>
                  ))}
                  <th className="px-3.5 py-3">
                    <span className="sr-only">{t("refunds.colActions")}</span>
                  </th>
                </tr>
              </thead>
              <tbody>
                {data.rows.map((r) => (
                  <tr key={`${r.kind}-${r.id}`} className="border-t border-[var(--kit-row)]">
                    <td className="px-3.5 py-2.5 font-extrabold">
                      {r.order_id ? (
                        <Link href={`/orders/${r.order_id}`} className="hover:underline">
                          {r.order_reference ?? "—"}
                        </Link>
                      ) : (
                        (r.order_reference ?? "—")
                      )}
                    </td>
                    <td className="px-3.5 py-2.5">{r.customer ?? "—"}</td>
                    <td className="max-w-[200px] truncate px-3.5 py-2.5" title={r.reason ?? undefined}>
                      {reasonLabel(r)}
                    </td>
                    <td className="px-3.5 py-2.5">{payerLabel(r)}</td>
                    <td className="whitespace-nowrap px-3.5 py-2.5 font-extrabold tabular-nums">{money(r.amount_minor, r.currency)}</td>
                    <td className="px-3.5 py-2.5">{methodLabel(r.sent_to)}</td>
                    <td className="px-3.5 py-2.5">
                      <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2.5 py-[3px] text-xs font-bold ${PILL[r.status]}`} title={r.failure_reason ?? undefined}>
                        <span aria-hidden="true" className="h-1.5 w-1.5 rounded-full bg-current" />
                        {t(`refunds.status_${r.status}` as MessageKey)}
                      </span>
                    </td>
                    <td className="whitespace-nowrap px-3.5 py-2.5 text-ink-muted tabular-nums">{waitLength(r.age_minutes, locale)}</td>
                    <td className="px-3.5 py-2.5">
                      <RefundActions row={r} />
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </section>
    </>
  );
}

function Figure({
  label,
  value,
  note,
  tone,
  line,
  color,
  dark = false,
  href,
}: {
  label: string;
  value: string;
  note: string;
  tone: "good" | "bad" | "neutral";
  line: number[];
  color: string;
  dark?: boolean;
  href?: string;
}) {
  const noteColour = tone === "good" ? (dark ? "text-[#7be09a]" : "text-[var(--k-good-strong)]") : tone === "bad" ? (dark ? "text-[#ff8a80]" : "text-[var(--k-bad-text)]") : dark ? "text-[#bdb4aa]" : "text-ink-muted";
  return (
    <section className={`relative flex flex-col gap-1.5 rounded-2xl px-[18px] py-4 ${dark ? "bg-[var(--kit-dark)] text-white" : "border bg-surface"}`}>
      <h2 className={`m-0 text-[13px] font-semibold ${dark ? "text-[#bdb4aa]" : "text-ink-muted"}`}>
        {href ? (
          <Link href={href} className="after:absolute after:inset-0 after:rounded-2xl">
            {label}
          </Link>
        ) : (
          label
        )}
      </h2>
      <div className="flex items-end justify-between gap-2">
        <div className="min-w-0">
          <p className="m-0 whitespace-nowrap text-[26px] font-extrabold leading-[1.1] tracking-[-0.6px] tabular-nums">{value}</p>
          <p className={`m-0 mt-1 text-xs font-bold ${noteColour}`}>{note}</p>
        </div>
        {line.length > 1 && <Sparkline values={line} color={color} />}
      </div>
    </section>
  );
}
