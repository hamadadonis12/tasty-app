import Link from "next/link";

import { LoadFailure } from "@/components/load-failure";
import { ExportForm, mayExport } from "@/components/export-form";
import { Popover } from "@/components/menus";
import { SavedViews } from "@/components/saved-views";
import { currentUser } from "@/lib/session";
import { pageParam } from "@/components/pager";
import { ApiError, api, apiPage, money } from "@/lib/api";
import { BUSINESS_TIME_ZONE, waitLength } from "@/lib/format";
import type { AdminOrderRow, OrderViews } from "@/lib/types";
import { PageHeader } from "@/components/page";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";

export const dynamic = "force-dynamic";

const STATUSES = ["scheduled", "placed", "accepted", "preparing", "ready", "dispatched", "picked_up", "delivered", "cancelled"];
const VIEWS = ["live", "late", "no_driver", "cancelled", "refunds"] as const;
const PAYMENTS = ["cash", "mpesa", "orange_money", "airtel_money"] as const;
const DAYS = ["today", "yesterday", "week"] as const;
const DAY = /^\d{4}-\d{2}-\d{2}$/;
const UUID = /^[0-9a-f-]{36}$/i;

/** The pill and bar colour for where an order stands. */
function look(order: AdminOrderRow): { pill: string; bar: string } {
  const stage = order.stage ?? "";
  if (order.status === "cancelled") return { pill: "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]", bar: "bg-[#b3261e]" };
  if (order.status === "delivered") return { pill: "bg-[var(--k-good-bg)] text-[var(--k-good-text)]", bar: "bg-[#2da44e]" };
  if (order.flag?.kind === "no_driver" || (order.status === "ready" && (stage === "" || stage === "offerPending")))
    return { pill: "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]", bar: "bg-[#b3261e]" };
  if (["pickedUp", "toCustomer", "arrived", "handover"].includes(stage) || order.status === "picked_up")
    return { pill: "bg-[var(--k-warn-bg)] text-[var(--k-warn-text)]", bar: "bg-[#ff9930]" };
  if (order.status === "placed" || order.status === "scheduled") return { pill: "bg-[var(--k-neutral-bg)] text-[var(--k-neutral-text)]", bar: "bg-[#c9c1b8]" };
  return { pill: "bg-[var(--k-info-bg)] text-[var(--k-info-text)]", bar: "bg-[#2f6fc4]" };
}

/** 1846 as "1 846", with an ordinary space. */
function grouped(n: number): string {
  return n.toLocaleString("fr-FR").replace(/\s/g, " ");
}

function dayIn(offsetDays: number): string {
  return new Intl.DateTimeFormat("en-CA", { year: "numeric", month: "2-digit", day: "2-digit", timeZone: BUSINESS_TIME_ZONE }).format(
    new Date(Date.now() - offsetDays * 86_400_000),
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

/**
 * Every order on the platform, as the portal redesign draws it (Dec 2026):
 * views with their counts (live, late, waiting for a driver, cancelled,
 * refunds), filters by zone, restaurant, payment and day, and one row per
 * order with its driver, progress and anything wrong with it.
 *
 * Finding a past order by reference, name or phone (audit NF-135) is the top
 * bar's search, which opens this list searched.
 */
export default async function OrdersPage({
  searchParams,
}: {
  searchParams: Promise<{ q?: string; status?: string; from?: string; to?: string; page?: string; view?: string; zone?: string; restaurant?: string; payment?: string; day?: string }>;
}) {
  const t = await getT();
  const locale = await getLocale();
  const filters = await searchParams;
  const page = pageParam(filters.page);
  const user = await currentUser();

  // Only values the API accepts: a bad one typed in the address bar is ignored,
  // not turned into an error page.
  const day = DAYS.find((d) => d === filters.day);
  const period = day === "today" ? { from: dayIn(0), to: dayIn(0) } : day === "yesterday" ? { from: dayIn(1), to: dayIn(1) } : day === "week" ? { from: dayIn(6), to: dayIn(0) } : null;
  const kept = {
    q: filters.q?.trim().slice(0, 100) || undefined,
    status: filters.status && STATUSES.includes(filters.status) ? filters.status : undefined,
    view: VIEWS.find((v) => v === filters.view),
    zone: filters.zone && UUID.test(filters.zone) ? filters.zone : undefined,
    restaurant: filters.restaurant && UUID.test(filters.restaurant) ? filters.restaurant : undefined,
    payment: PAYMENTS.find((p) => p === filters.payment),
    day,
    from: period?.from ?? (filters.from && DAY.test(filters.from) ? filters.from : undefined),
    to: period?.to ?? (filters.to && DAY.test(filters.to) ? filters.to : undefined),
  };
  // What goes to the API (the day picker becomes a period).
  const forApi = { ...kept, day: undefined };

  const query = new URLSearchParams({ per_page: "25", page: String(page) });
  for (const [key, value] of Object.entries(forApi)) if (value) query.set(key, value);
  const viewQuery = new URLSearchParams();
  for (const [key, value] of Object.entries({ ...forApi, view: undefined })) if (value) viewQuery.set(key, value);

  let result: Awaited<ReturnType<typeof apiPage<AdminOrderRow>>>;
  let views: OrderViews | null;
  try {
    [result, views] = await Promise.all([
      apiPage<AdminOrderRow>(`/admin/orders?${query}`),
      api<OrderViews>(`/admin/orders/views?${viewQuery}`).catch(() => null),
    ]);
  } catch (error) {
    return <LoadFailure what={t("orders.what")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  /** This page's address with one filter changed (and back to page 1). */
  const link = (change: Partial<Record<keyof typeof kept, string | undefined>>) => {
    const next = new URLSearchParams();
    const merged = { ...kept, ...change };
    // A day picked replaces typed dates.
    if (change.day !== undefined || merged.day) {
      delete (merged as Record<string, unknown>).from;
      delete (merged as Record<string, unknown>).to;
    }
    for (const [key, value] of Object.entries(merged)) if (value) next.set(key, value);
    return `/orders${next.size ? `?${next}` : ""}`;
  };
  const counts = views?.counts;
  const savedQuery = new URLSearchParams(Object.entries(kept).filter((e): e is [string, string] => Boolean(e[1]))).toString();
  const permissions = user?.permissions ?? null;
  const zoneName = views?.zones.find((z) => z.id === kept.zone)?.name;
  const restaurantName = views?.restaurants.find((r) => r.id === kept.restaurant)?.name;

  const menu = (label: string, current: boolean, options: { label: string; href: string; on: boolean }[]) => (
    <Popover
      label={label}
      width="w-60"
      buttonClassName={`tl-btn-quiet !h-10 !rounded-xl ${current ? "!border-ink" : ""}`}
      button={
        <>
          <span className="max-w-40 truncate">{label}</span> <span aria-hidden="true">▾</span>
        </>
      }
    >
      <ul className="m-0 max-h-80 list-none overflow-y-auto p-0">
        {options.map((o) => (
          <li key={o.href}>
            <Link href={o.href} aria-current={o.on ? "true" : undefined} className={`flex min-h-9 items-center rounded-[10px] px-2.5 text-[13px] hover:bg-muted ${o.on ? "font-extrabold" : "font-medium"}`}>
              <span className="flex-1 truncate">{o.label}</span>
              {o.on && <span aria-hidden="true">✓</span>}
            </Link>
          </li>
        ))}
      </ul>
    </Popover>
  );

  return (
    <>
      <PageHeader
        title={t("orders.title")}
        description={t("orders.designDesc")}
        actions={
          <>
            <SavedViews path="/orders" query={savedQuery} />
            {mayExport(permissions) && (
              <Popover label={t("orders.downloadCsv")} width="w-80" buttonClassName="tl-btn-quiet !h-10 !rounded-xl" button={t("orders.downloadCsv")}>
                <ExportForm kind="orders" filters={forApi} permissions={permissions} />
              </Popover>
            )}
          </>
        }
      />

      <div className="flex flex-wrap items-center gap-2.5">
        <nav className="tl-seg max-w-full overflow-x-auto" aria-label={t("orders.views")}>
          <Link href={link({ view: undefined })} aria-current={kept.view ? undefined : "page"}>
            {t("orders.view_all")}
            {counts && <span className="ml-1.5 tabular-nums">{grouped(counts.all)}</span>}
          </Link>
          {VIEWS.map((v) => (
            <Link key={v} href={link({ view: v })} aria-current={kept.view === v ? "page" : undefined}>
              {t(`orders.view_${v}` as MessageKey)}
              {counts && <span className="ml-1.5 tabular-nums">{grouped(counts[v])}</span>}
            </Link>
          ))}
        </nav>
        <div className="flex-1" />
        <div className="flex flex-wrap items-center gap-2">
          {menu(
            zoneName ? t("orders.zoneIs", { zone: zoneName }) : t("orders.zoneAll"),
            Boolean(kept.zone),
            [{ label: t("orders.anyZone"), href: link({ zone: undefined }), on: !kept.zone }, ...(views?.zones ?? []).map((z) => ({ label: z.name, href: link({ zone: z.id }), on: kept.zone === z.id }))],
          )}
          {menu(
            restaurantName ?? t("orders.restaurant"),
            Boolean(kept.restaurant),
            [
              { label: t("orders.anyRestaurant"), href: link({ restaurant: undefined }), on: !kept.restaurant },
              ...(views?.restaurants ?? []).map((r) => ({ label: r.name, href: link({ restaurant: r.id }), on: kept.restaurant === r.id })),
            ],
          )}
          {menu(
            kept.payment ? t(`pay.${kept.payment}` as MessageKey) : t("orders.payment"),
            Boolean(kept.payment),
            [{ label: t("orders.anyPayment"), href: link({ payment: undefined }), on: !kept.payment }, ...PAYMENTS.map((p) => ({ label: t(`pay.${p}` as MessageKey), href: link({ payment: p }), on: kept.payment === p }))],
          )}
          {menu(
            kept.day ? t(`orders.day_${kept.day}` as MessageKey) : kept.from || kept.to ? `${kept.from ?? "…"} – ${kept.to ?? "…"}` : t("orders.anyDay"),
            Boolean(kept.day || kept.from || kept.to),
            [
              { label: t("orders.anyDay"), href: link({ day: undefined, from: undefined, to: undefined }), on: !kept.day && !kept.from && !kept.to },
              ...DAYS.map((d) => ({ label: t(`orders.day_${d}` as MessageKey), href: link({ day: d }), on: kept.day === d })),
            ],
          )}
        </div>
      </div>

      {(kept.q || kept.status) && (
        <div className="flex flex-wrap gap-2 text-[13px]">
          {kept.q && (
            <Link href={link({ q: undefined })} className="inline-flex items-center gap-2 rounded-full border bg-surface px-3 py-1 font-semibold">
              {t("orders.searchedFor", { query: kept.q })} <span aria-label={t("page.clearFilters")}>×</span>
            </Link>
          )}
          {kept.status && (
            <Link href={link({ status: undefined })} className="inline-flex items-center gap-2 rounded-full border bg-surface px-3 py-1 font-semibold">
              {t(`orderStatus.${kept.status}` as MessageKey)} <span aria-label={t("page.clearFilters")}>×</span>
            </Link>
          )}
        </div>
      )}

      <section className="overflow-hidden rounded-2xl border bg-surface">
        {result.items.length === 0 ? (
          <div className="px-5 py-10 text-center">
            <p className="m-0 font-bold">{t("orders.none")}</p>
            <p className="m-0 mt-1 text-[13px] text-ink-muted">{t("orders.noneDetail")}</p>
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[980px] border-collapse text-[13px]">
              <thead>
                <tr className="text-left text-xs font-semibold text-ink-muted">
                  <th className="px-3.5 py-3 font-semibold">{t("src_deliveries_page.order")}</th>
                  <th className="px-3.5 py-3 font-semibold">{t("src_c_promotion_create.restaurant")}</th>
                  <th className="px-3.5 py-3 font-semibold">{t("orders.customer")}</th>
                  <th className="px-3.5 py-3 font-semibold">{t("orders.driver")}</th>
                  <th className="px-3.5 py-3 font-semibold">{t("orders.status")}</th>
                  <th className="px-3.5 py-3 font-semibold">{t("orders.progress")}</th>
                  <th className="px-3.5 py-3 font-semibold">{t("src_deliveries_page.total")}</th>
                  <th className="px-3.5 py-3">
                    <span className="sr-only">{t("orders.attention")}</span>
                  </th>
                </tr>
              </thead>
              <tbody>
                {result.items.map((order) => {
                  const tone = look(order);
                  const time = order.placed_at
                    ? new Intl.DateTimeFormat(locale === "en" ? "en-GB" : "fr-FR", { hour: "2-digit", minute: "2-digit", hourCycle: "h23", timeZone: BUSINESS_TIME_ZONE }).format(new Date(order.placed_at))
                    : "—";
                  const live = ["placed", "accepted", "preparing", "ready", "dispatched", "picked_up"].includes(order.status);
                  return (
                    <tr key={order.id} className="relative border-t border-[var(--kit-row)] hover:bg-[var(--kit-row)]">
                      <td className="px-3.5 py-2.5">
                        <Link href={`/orders/${order.id}`} className="font-extrabold text-ink after:absolute after:inset-0">
                          {order.reference}
                        </Link>
                        <span className="block max-w-[200px] truncate text-xs text-ink-muted">{[time, order.zone].filter(Boolean).join(" · ")}</span>
                      </td>
                      <td className="px-3.5 py-2.5">
                        {order.restaurant ? (
                          <span className="flex items-center gap-2.5">
                            <span aria-hidden="true" className="inline-flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-full bg-[var(--k-avatar-bg)] text-[11px] font-extrabold text-[#141414]">
                              {initialsOf(order.restaurant)}
                            </span>
                            <span className="min-w-0">
                              <span className="block truncate font-bold">{order.restaurant}</span>
                              <span className="block truncate text-xs text-ink-muted">{order.branch ?? t("orders.restaurantWord")}</span>
                            </span>
                          </span>
                        ) : (
                          "—"
                        )}
                      </td>
                      <td className="px-3.5 py-2.5">{order.customer_name ?? "—"}</td>
                      <td className="px-3.5 py-2.5">
                        {order.driver?.name ? (
                          <span className="flex items-center gap-2.5">
                            <span aria-hidden="true" className="inline-flex h-[30px] w-[30px] shrink-0 items-center justify-center rounded-full bg-[var(--k-info-bg)] text-[11px] font-extrabold text-[#141414]">
                              {initialsOf(order.driver.name)}
                            </span>
                            <span className="min-w-0">
                              <span className="block truncate font-bold">{order.driver.name}</span>
                              <span className="block truncate text-xs text-ink-muted">{order.driver.company ?? "TastyLife"}</span>
                            </span>
                          </span>
                        ) : live && ["ready", "dispatched"].includes(order.status) ? (
                          <span className="text-ink-muted">{t("orders.lookingForDriver")}</span>
                        ) : (
                          <span className="text-ink-muted">—</span>
                        )}
                      </td>
                      <td className="px-3.5 py-2.5">
                        <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2.5 py-[3px] text-xs font-bold ${tone.pill}`}>
                          <span aria-hidden="true" className="h-1.5 w-1.5 rounded-full bg-current" />
                          {order.status_label}
                        </span>
                        {order.scheduled_for && <span className="mt-1 block text-xs text-ink-muted">{t("orders.forLater")}</span>}
                      </td>
                      <td className="px-3.5 py-2.5">
                        {typeof order.progress === "number" && (
                          <span className="block h-1.5 w-[110px] rounded-full bg-[var(--kit-row)]" role="img" aria-label={t("orders.progressValue", { percent: order.progress })}>
                            <span className={`block h-full rounded-full ${tone.bar}`} style={{ width: `${Math.max(4, order.progress)}%` }} />
                          </span>
                        )}
                      </td>
                      <td className="whitespace-nowrap px-3.5 py-2.5 font-extrabold tabular-nums">{money(order.total_centimes, order.currency)}</td>
                      <td className="whitespace-nowrap px-3.5 py-2.5 text-xs font-bold text-[var(--k-bad-text)]">
                        {order.flag?.kind === "late" && t("orders.flagLate", { duration: waitLength(order.flag.minutes, locale) })}
                        {order.flag?.kind === "no_driver" && t("orders.flagNoDriver", { duration: waitLength(order.flag.minutes, locale) })}
                        {order.flag?.kind === "refund" && (
                          <span className={order.flag.refunded ? "text-ink-muted" : ""}>
                            {t(order.flag.refunded ? "orders.flagRefunded" : "orders.flagRefund", { amount: money(order.flag.amount_minor, order.currency) })}
                          </span>
                        )}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}
      </section>

      <nav className="flex flex-wrap items-center justify-between gap-3 text-[13px]" aria-label={t("pager.label")}>
        <span className="tabular-nums text-ink-muted">
          {t("orders.showingLive", { shown: result.items.length, total: grouped(result.total ?? result.items.length) })}
        </span>
        <span className="flex gap-2">
          {page > 1 ? (
            <Link href={`${link({})}${link({}).includes("?") ? "&" : "?"}page=${page - 1}`} rel="prev" className="tl-btn-quiet !h-10 !rounded-xl">
              {t("pager.previous")}
            </Link>
          ) : (
            <span aria-disabled="true" className="tl-btn-quiet !h-10 !rounded-xl opacity-45">
              {t("pager.previous")}
            </span>
          )}
          {(result.total === null ? result.items.length >= result.perPage : page * result.perPage < result.total) ? (
            <Link href={`${link({})}${link({}).includes("?") ? "&" : "?"}page=${page + 1}`} rel="next" className="tl-btn-quiet !h-10 !rounded-xl">
              {t("pager.next")}
            </Link>
          ) : (
            <span aria-disabled="true" className="tl-btn-quiet !h-10 !rounded-xl opacity-45">
              {t("pager.next")}
            </span>
          )}
        </span>
      </nav>
    </>
  );
}
