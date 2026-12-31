import Link from "next/link";

import { ExportForm, mayExport } from "@/components/export-form";
import { LoadFailure } from "@/components/load-failure";
import { Popover } from "@/components/menus";
import { PageHeader } from "@/components/page";
import { ApiError, api, money } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";
import { currentUser } from "@/lib/session";

export const dynamic = "force-dynamic";

const VIEWS = ["open", "busy", "offline_rush", "paused"] as const;
const HEALTH = ["good", "watch", "poor"] as const;
const UUID = /^[0-9a-f-]{36}$/i;

type Row = {
  id: string;
  name: string;
  zone: string | null;
  branches: number;
  status: string;
  now: "open" | "busy" | "offline_rush" | "paused" | "closed" | string;
  busy_minutes: number | null;
  health: number | null;
  rating: number | null;
  sales_today_minor: number;
  cancelled_percent: number | null;
  currency: string;
  phone: string | null;
};
type Board = {
  pipeline: { applications: number; documents: number; menu: number; ready: number };
  counts: Record<"all" | (typeof VIEWS)[number], number>;
  rows: Row[];
  zones: { id: string; name: string }[];
  cuisines: { id: string; name_en: string; name_fr: string }[];
  apply_url: string;
};

const NOW: Record<string, string> = {
  open: "bg-[var(--k-good-bg)] text-[var(--k-good-text)]",
  busy: "bg-[var(--k-warn-bg)] text-[var(--k-warn-text)]",
  offline_rush: "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]",
  paused: "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]",
  closed: "bg-[var(--k-neutral-bg)] text-[var(--k-neutral-text)]",
};

/**
 * Restaurants, as the portal redesign draws them (Dec 2026): where new
 * restaurants stand on the way to going live, what each one is doing now,
 * a health score over 30 days, rating, today's sales and the share
 * cancelled. Restaurants run their menu, hours and staff in their own portal.
 */
export default async function RestaurantsPage({ searchParams }: { searchParams: Promise<{ view?: string; zone?: string; cuisine?: string; health?: string; search?: string; status?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const asked = await searchParams;
  const kept = {
    view: VIEWS.find((v) => v === asked.view),
    zone: asked.zone && UUID.test(asked.zone) ? asked.zone : undefined,
    cuisine: asked.cuisine && UUID.test(asked.cuisine) ? asked.cuisine : undefined,
    health: HEALTH.find((h) => h === asked.health),
    search: asked.search?.trim().slice(0, 120) || undefined,
    // Not live yet (the "Ready to go live" card): filtered here, from the rows.
    status: asked.status === "pending" ? "pending" : undefined,
  };
  const query = new URLSearchParams();
  for (const [k, v] of Object.entries(kept)) if (v && k !== "status") query.set(k, v);

  let board: Board;
  try {
    board = await api<Board>(`/admin/restaurants/board${query.size ? `?${query}` : ""}`);
  } catch (error) {
    return <LoadFailure what={t("src_layout.restaurants")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }
  if (kept.status) board = { ...board, rows: board.rows.filter((r) => r.status === kept.status) };
  const permissions = (await currentUser())?.permissions ?? null;
  const link = (change: Partial<Record<keyof typeof kept, string | undefined>>) => {
    const q = new URLSearchParams();
    for (const [k, v] of Object.entries({ ...kept, ...change })) if (v) q.set(k, v);
    return `/restaurants${q.size ? `?${q}` : ""}`;
  };
  const menu = (label: string, on: boolean, options: { label: string; href: string; on: boolean }[]) => (
    <Popover label={label} width="w-60" buttonClassName={`tl-btn-quiet !h-10 !rounded-xl ${on ? "!border-ink" : ""}`} button={<>{label} <span aria-hidden="true">▾</span></>}>
      <ul className="m-0 max-h-80 list-none overflow-y-auto p-0">
        {options.map((o) => (
          <li key={o.href}>
            <Link href={o.href} className={`flex min-h-9 items-center rounded-[10px] px-2.5 text-[13px] hover:bg-muted ${o.on ? "font-extrabold" : "font-medium"}`}>
              <span className="flex-1 truncate">{o.label}</span>
              {o.on && <span aria-hidden="true">✓</span>}
            </Link>
          </li>
        ))}
      </ul>
    </Popover>
  );
  const cuisineName = (c: { name_en: string; name_fr: string }) => (locale === "fr" ? c.name_fr : c.name_en);

  return (
    <>
      <PageHeader
        title={t("src_layout.restaurants")}
        description={t("rst.desc")}
        actions={
          <>
            <Link href="/finance#commission" className="tl-btn-quiet !h-10 !rounded-xl">
              {t("rst.commissionPlans")}
            </Link>
            {mayExport(permissions) && (
              <Popover label={t("page.download")} width="w-80" buttonClassName="tl-btn-quiet !h-10 !rounded-xl" button={t("orders.downloadCsv")}>
                <ExportForm kind="restaurants" filters={{ search: kept.search }} permissions={permissions} />
              </Popover>
            )}
            <Popover
              label={t("rst.invite")}
              width="w-80"
              align="right"
              buttonClassName="inline-flex h-10 items-center rounded-xl bg-primary px-3.5 text-[13px] font-bold text-on-primary hover:bg-primary-hover"
              button={t("rst.invite")}
            >
              <div className="space-y-2 p-2 text-[13px]">
                <p className="m-0">{t("rst.inviteText")}</p>
                <p className="m-0 select-all break-all rounded-[10px] border bg-[var(--kit-field)] px-2.5 py-2 font-bold">{board.apply_url}</p>
                <p className="m-0 text-xs text-ink-muted">{t("rst.inviteThen")}</p>
              </div>
            </Popover>
          </>
        }
      />

      {/* On the way to going live. */}
      <section aria-label={t("rst.pipeline")} className="grid grid-cols-1 gap-3.5 sm:grid-cols-2 xl:grid-cols-4">
        {(
          [
            ["rst.applications", board.pipeline.applications, "bg-[var(--kit-dark)]", "/applications"],
            ["rst.documents", board.pipeline.documents, "bg-[#2f6fc4]", "/restaurant-kyc"],
            ["rst.menuPhotos", board.pipeline.menu, "bg-[#ff9930]", "/catalogue"],
            ["rst.readyLive", board.pipeline.ready, "bg-[#2da44e]", "/restaurants?status=pending"],
          ] as const
        ).map(([key, n, bar, href]) => (
          <Link key={key} href={href} className="flex flex-col gap-1 rounded-2xl border bg-surface px-[18px] pb-3.5 pt-4 hover:bg-[var(--kit-row)]">
            <span aria-hidden="true" className={`mb-2 block h-1 rounded-full ${bar}`} />
            <span className="text-xs font-bold text-ink-muted">{t(key)}</span>
            <span className="text-[26px] font-extrabold leading-none tabular-nums">{n}</span>
          </Link>
        ))}
      </section>

      <div className="flex flex-wrap items-center gap-2.5">
        <nav className="tl-seg max-w-full overflow-x-auto" aria-label={t("rst.views")}>
          <Link href={link({ view: undefined })} aria-current={kept.view ? undefined : "page"}>
            {t("orders.view_all")} <span className="tabular-nums">{board.counts.all}</span>
          </Link>
          {VIEWS.map((v) => (
            <Link key={v} href={link({ view: v })} aria-current={kept.view === v ? "page" : undefined}>
              {t(`rst.view_${v}` as MessageKey)} <span className="tabular-nums">{board.counts[v]}</span>
            </Link>
          ))}
        </nav>
        <div className="flex-1" />
        {kept.status && (
          <Link href={link({ status: undefined })} className="inline-flex items-center gap-2 rounded-full border bg-surface px-3 py-1 text-[13px] font-semibold">
            {t("rst.notLiveYet")} <span aria-label={t("page.clearFilters")}>×</span>
          </Link>
        )}
        {menu(board.zones.find((z) => z.id === kept.zone)?.name ?? t("rst.zone"), Boolean(kept.zone), [
          { label: t("orders.anyZone"), href: link({ zone: undefined }), on: !kept.zone },
          ...board.zones.map((z) => ({ label: z.name, href: link({ zone: z.id }), on: kept.zone === z.id })),
        ])}
        {menu(
          (() => {
            const c = board.cuisines.find((x) => x.id === kept.cuisine);
            return c ? cuisineName(c) : t("rst.cuisine");
          })(),
          Boolean(kept.cuisine),
          [{ label: t("rst.anyCuisine"), href: link({ cuisine: undefined }), on: !kept.cuisine }, ...board.cuisines.map((c) => ({ label: cuisineName(c), href: link({ cuisine: c.id }), on: kept.cuisine === c.id }))],
        )}
        {menu(kept.health ? t(`rst.health_${kept.health}` as MessageKey) : t("rst.health"), Boolean(kept.health), [
          { label: t("rst.anyHealth"), href: link({ health: undefined }), on: !kept.health },
          ...HEALTH.map((h) => ({ label: t(`rst.health_${h}` as MessageKey), href: link({ health: h }), on: kept.health === h })),
        ])}
      </div>

      <section className="overflow-hidden rounded-2xl border bg-surface">
        {board.rows.length === 0 ? (
          <p className="m-0 px-5 py-10 text-center text-[13px] text-ink-muted">{t("rst.none")}</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[860px] border-collapse text-[13px]">
              <thead>
                <tr className="text-left text-xs font-semibold text-ink-muted">
                  {["rst.colRestaurant", "rst.colNow", "rst.colHealth", "drv.rating", "rst.colSales", "rst.colCancelled"].map((k) => (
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
                {board.rows.map((r) => {
                  const bar = r.health === null ? "" : r.health >= 90 ? "bg-[#2da44e]" : r.health >= 80 ? "bg-[#ff9930]" : "bg-[#b3261e]";
                  return (
                    <tr key={r.id} className="border-t border-[var(--kit-row)]">
                      <td className="w-[30%] max-w-[18rem] px-3.5 py-2.5">
                        <span className="flex min-w-0 items-center gap-2.5">
                          <span aria-hidden="true" className="inline-flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-full bg-[var(--k-warn-bg)] text-[11px] font-extrabold text-[#141414]">
                            {initialsOf(r.name)}
                          </span>
                          <span className="min-w-0">
                            <Link href={`/restaurants/${r.id}`} className="block truncate font-bold hover:underline">
                              {r.name}
                            </Link>
                            <span className="block truncate text-xs text-ink-muted">
                              {[r.zone, r.branches > 1 ? t("rst.branches", { count: r.branches }) : null].filter(Boolean).join(" · ")}
                            </span>
                          </span>
                        </span>
                      </td>
                      <td className="px-3.5 py-2.5">
                        <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2.5 py-[3px] text-xs font-bold ${NOW[r.now] ?? "bg-[var(--k-neutral-bg)] text-[var(--k-neutral-text)]"}`}>
                          <span aria-hidden="true" className="h-1.5 w-1.5 rounded-full bg-current" />
                          {r.now === "busy" && r.busy_minutes ? t("rst.busyPlus", { minutes: r.busy_minutes }) : t(`rst.now_${r.now}` as MessageKey)}
                        </span>
                      </td>
                      <td className="px-3.5 py-2.5">
                        {r.health === null ? (
                          <span className="text-ink-muted">—</span>
                        ) : (
                          <span className="flex items-center gap-2.5">
                            <span className="block h-1.5 w-[70px] rounded-full bg-[var(--kit-row)]">
                              <span className={`block h-full rounded-full ${bar}`} style={{ width: `${r.health}%` }} />
                            </span>
                            <b className="tabular-nums">{r.health}</b>
                          </span>
                        )}
                      </td>
                      <td className="px-3.5 py-2.5 tabular-nums">{r.rating === null ? "—" : `★ ${r.rating}`}</td>
                      <td className="whitespace-nowrap px-3.5 py-2.5 font-extrabold tabular-nums">{money(r.sales_today_minor, r.currency)}</td>
                      <td className={`px-3.5 py-2.5 font-bold tabular-nums ${r.cancelled_percent !== null && r.cancelled_percent >= 2.5 ? "text-[var(--k-bad-text)]" : ""}`}>
                        {r.cancelled_percent === null ? "—" : `${r.cancelled_percent.toLocaleString(locale === "en" ? "en-GB" : "fr-FR")}%`}
                      </td>
                      <td className="px-3.5 py-2.5">
                        <span className="flex justify-end gap-2">
                          {r.phone && (
                            <Popover label={t("inbox.call")} width="w-56" buttonClassName="tl-btn-quiet !h-9 !rounded-[10px]" button={t("inbox.call")}>
                              <a href={`tel:${r.phone}`} className="block p-2 text-[13px] font-bold">
                                {r.phone}
                              </a>
                            </Popover>
                          )}
                          <Link href={`/restaurants/${r.id}`} className="inline-flex h-9 items-center rounded-[10px] bg-primary px-3 text-[13px] font-bold text-on-primary">
                            {t("refunds.open")}
                          </Link>
                        </span>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}
      </section>
      <p className="m-0 text-xs text-ink-muted">{t("rst.healthNote")}</p>
    </>
  );
}

function initialsOf(name: string): string {
  return (
    name
      .split(/\s+/)
      .filter((w) => /^[\p{L}\p{N}]/u.test(w))
      .slice(0, 2)
      .map((w) => w[0]!.toUpperCase())
      .join("") || "·"
  );
}
