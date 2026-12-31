import { codeLabel } from "@/lib/labels";

import { Popover } from "@/components/menus";
import { PageHeader } from "@/components/page";
import { RevealPhone } from "@/components/reveal-phone";
import { initials } from "@/components/ui";
import { BUSINESS_TIME_ZONE, intlTag, type Locale } from "@/lib/format";
import type { MessageKey, Translator } from "@/lib/i18n/translate";
import type { Restaurant } from "@/lib/types";

export type Day = { date: string; orders: number; sales_minor: number; cancelled: number; ready_on_time_percent: number | null };
export type Overview = {
  now: string;
  health: number | null;
  rating: number | null;
  cuisine: string | null;
  zones: string[];
  owner_phone_masked: string | null;
  currency: string;
  since: string | null;
  week: {
    sales_minor: number;
    sales_before_minor: number;
    orders: number;
    orders_before: number;
    accept_seconds: number | null;
    ready_on_time_percent: number | null;
    ready_on_time_before_percent: number | null;
    cancelled_percent: number | null;
    cancelled_before_percent: number | null;
    by_day: Day[];
  };
  business: {
    rccm: string | null;
    nif: string | null;
    contract: { version: number; accepted_at: string } | null;
    commission: { percent: number; fixed_minor: number } | null;
    payout_account: { label: string | null; method: string | null } | null;
    /** The day statements are made, 1 = Monday. */
    payout_weekday?: number;
  };
  branches: { id: string; name: string; address: string | null; now: string; busy_minutes: number | null; hours_today: string | null; zone: string | null; orders_today: number }[];
  menu: { dishes: number; with_photos: number; sold_out: { item: string; branch: string }[]; last_change_at: string | null };
  people: { owner: string | null; owner_email: string | null; managers: string[]; staff: number };
  watch: { kind: string; type?: string; date?: string }[];
  pos: { id: string; status: string; environment: string; store_status: string | null } | null;
};

/** The overview's shape, checked: anything else is treated as not loaded. */
export function isOverview(x: unknown): x is Overview {
  const o = x as Overview | null;
  return !!o && typeof o === "object" && !!o.week && Array.isArray(o.week.by_day) && Array.isArray(o.branches) && !!o.menu && !!o.people && Array.isArray(o.watch);
}

export const NOW_PILL: Record<string, string> = {
  open: "bg-[var(--k-good-bg)] text-[var(--k-good-text)]",
  busy: "bg-[var(--k-warn-bg)] text-[var(--k-warn-text)]",
  paused: "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]",
  closed: "bg-[var(--k-neutral-bg)] text-[var(--k-neutral-text)]",
  pending: "bg-[var(--k-warn-bg)] text-[var(--k-warn-text)]",
  suspended: "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]",
};
export function Dot({ className, children }: { className: string; children: React.ReactNode }) {
  return (
    <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2.5 py-[3px] text-xs font-bold ${className}`}>
      <span aria-hidden="true" className="h-1.5 w-1.5 rounded-full bg-current" />
      {children}
    </span>
  );
}

/**
 * A restaurant's head, the same on each of its pages (portal redesign, Dec
 * 2026): initials, name, what it is doing now and its health score; cuisine,
 * zones, since when and the owner; Call owner and Pause.
 */
export async function RestaurantHead({
  restaurant,
  overview,
  reveal,
  t,
  locale,
  crumbs = [],
}: {
  restaurant: Restaurant;
  overview: Overview | null;
  reveal: boolean;
  t: Translator;
  locale: Locale;
  /** Pages above this one, after Restaurants (the restaurant, on its till page). */
  crumbs?: { label: string; href?: string }[];
}) {
  const tag = intlTag(locale);
  const date = (iso: string, opts: Intl.DateTimeFormatOptions) => new Intl.DateTimeFormat(tag, { ...opts, timeZone: BUSINESS_TIME_ZONE }).format(new Date(iso));
  const active = restaurant.status === "active";
  const now = overview?.now ?? restaurant.status;
  const nowLabel =
    now === "open" || now === "paused" || now === "closed"
      ? t(`rsd.now_${now}` as MessageKey)
      : now === "busy"
        ? t("rst.now_busy")
        : codeLabel(t, "restaurantStatusName", now);
  const zones = overview?.zones ?? [];
  const zoneText = zones.length <= 1 ? (zones[0] ?? null) : t("rsd.and", { a: zones.slice(0, -1).join(", "), b: zones[zones.length - 1]! });
  const subtitle = [
    overview?.cuisine ?? null,
    zoneText,
    overview?.since ? t("rsd.since", { date: date(overview.since, { month: "long", year: "numeric" }) }) : null,
    overview?.people.owner ? t("rsd.owner", { name: overview.people.owner }) + (overview.owner_phone_masked ? `, ${overview.owner_phone_masked}` : "") : null,
  ].filter(Boolean);

  return (
    <>
      <PageHeader
        title={restaurant.name}
        breadcrumbs={[{ label: t("src_layout.restaurants"), href: "/restaurants" }, ...crumbs]}
        leading={
          <span aria-hidden="true" className="grid h-16 w-16 shrink-0 place-items-center rounded-2xl bg-[var(--k-warm-bg)] text-[22px] font-extrabold text-[var(--k-warn-text)]">
            {initials(restaurant.name)}
          </span>
        }
        badges={
          <>
            <Dot className={NOW_PILL[now] ?? NOW_PILL.closed!}>{nowLabel}</Dot>
            {overview?.health != null && (
              <Dot className={overview.health >= 90 ? "bg-[var(--k-info-bg)] text-[var(--k-info-text)]" : overview.health >= 80 ? "bg-[var(--k-warn-bg)] text-[var(--k-warn-text)]" : "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]"}>
                {t("rst.health")} {overview.health}
              </Dot>
            )}
          </>
        }
        description={subtitle.length > 0 ? subtitle.join(" · ") : undefined}
        actions={
          <>
            <Popover label={t("rsd.callOwner")} width="w-72" buttonClassName="tl-btn-quiet !h-10 !rounded-xl" button={t("rsd.callOwner")}>
              <div className="space-y-2 p-2 text-[13px]">
                {overview?.people.owner ? (
                  <>
                    <p className="m-0 font-bold">{overview.people.owner}</p>
                    <RevealPhone masked={overview.owner_phone_masked} target="restaurant_owner" id={restaurant.id} allowed={reveal} />
                    <p className="m-0 text-xs text-ink-muted">{t("rsd.callOwnerText")}</p>
                  </>
                ) : (
                  <p className="m-0 text-ink-muted">{t("rsd.noOwner")}</p>
                )}
              </div>
            </Popover>
            <a
              href={`/restaurants/${restaurant.id}#status`}
              className={active ? "inline-flex h-10 items-center rounded-xl bg-[#b3261e] px-4 text-[13px] font-bold text-white hover:bg-[#9c2019]" : "tl-btn-quiet !h-10 !rounded-xl inline-flex items-center"}
            >
              {active ? t("rsd.pause") : t("rsd.changeStatus")}
            </a>
          </>
        }
      />

      {/* The second step after an approved application (staging report, finding 9). */}
      {restaurant.status === "pending" && (
        <div role="note" className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
          <p className="font-medium">{t("restaurant.pendingTitle")}</p>
          <p className="mt-1">
            {restaurant.setup?.submitted_at
              ? t("restaurant.pendingAsked")
              : restaurant.branches.length === 0
                ? t("restaurant.pendingNoBranch")
                : t("restaurant.pendingSetup")}
          </p>
        </div>
      )}
      {restaurant.status_reason && <p className="m-0 text-sm text-ink-muted">{restaurant.status_reason}</p>}
    </>
  );
}

/**
 * The restaurant's tabs as links, for its pages that live elsewhere (the
 * till connection): the same order as on the restaurant's own page.
 */
export function RestaurantLinks({ restaurantId, current, t }: { restaurantId: string; current: "integrations"; t: Translator }) {
  const page = `/restaurants/${restaurantId}`;
  const items: { key: string; href: string; label: string }[] = [
    { key: "overview", href: page, label: t("rsd.tabOverview") },
    { key: "branches", href: `${page}#branches`, label: t("src_restaurants_page.branches") },
    { key: "menu", href: `${page}#menu`, label: t("rsd.menu") },
    { key: "orders", href: `/orders?restaurant=${restaurantId}`, label: t("rsd.tabOrders") },
    { key: "money", href: `${page}#money`, label: t("rsd.money") },
    { key: "integrations", href: "", label: t("rsd.integrations") },
    { key: "documents", href: `/restaurant-kyc/${restaurantId}`, label: t("rsd.tabDocuments") },
    { key: "team", href: `${page}#people`, label: t("rsd.tabTeam") },
    { key: "reviews", href: `${page}#reviews`, label: t("rsd.reviews") },
    { key: "audit", href: `${page}#audit`, label: t("rsd.auditLog") },
  ];
  return (
    <nav aria-label={t("page.tabs")} className="tl-noscroll flex gap-1 overflow-x-auto overflow-y-hidden shadow-[inset_0_-1px_0_var(--tl-border)]">
      {items.map((item) =>
        item.key === current ? (
          <span key={item.key} aria-current="page" className="inline-flex min-h-11 shrink-0 items-center border-b-2 border-brand px-3 text-sm font-medium text-ink">
            {item.label}
          </span>
        ) : (
          <a key={item.key} href={item.href} className="inline-flex min-h-11 shrink-0 items-center border-b-2 border-transparent px-3 text-sm font-medium text-black/60 hover:border-line-strong hover:text-ink">
            {item.label}
          </a>
        ),
      )}
    </nav>
  );
}
