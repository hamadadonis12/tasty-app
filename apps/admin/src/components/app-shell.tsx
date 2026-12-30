"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { createContext, useCallback, useContext, useEffect, useState } from "react";

import { useT } from "@/components/i18n-provider";
import { Icon, type IconName } from "@/components/icons";
import { Popover } from "@/components/menus";
import { placeOf } from "@/lib/hubs";

export type ShellPage = { href: string; label: string };
export type ShellHub = { key: string; label: string; icon: IconName; tone?: "count" | "quiet" | "alert"; pages: ShellPage[] };
export type ShellSection = { label: string; hubs: ShellHub[] };

type Crumb = { label: string; href?: string };
const CrumbContext = createContext<(crumbs: Crumb[] | null) => void>(() => undefined);

type HubNav = { label: string; pages: ShellPage[]; current: string } | null;
const HubContext = createContext<HubNav>(null);

/** How many of a hub's pages the switcher shows before "More". */
const SHOWN = 3;

/**
 * The menu entry's other pages, as the portal redesign draws them: a small
 * switcher on the right of the page title (Live map · Deliveries · Failed ·
 * Zones and surge), never a row of tabs above the page. A hub with more
 * pages than fit keeps the rest under "More". Shown on the hub's own pages
 * only: a record (an order, a restaurant) has its own tabs instead.
 */
export function HubSwitch() {
  const nav = useContext(HubContext);
  const t = useT();
  if (!nav) return null;
  const first = nav.pages.slice(0, SHOWN);
  const rest = nav.pages.slice(SHOWN);
  const currentInRest = rest.find((p) => p.href === nav.current) ?? null;
  return (
    <nav aria-label={nav.label} className="tl-seg max-w-full flex-wrap print:hidden" data-testid="hub-switch">
      {first.map((p) => (
        <Link key={p.href} href={p.href} aria-current={p.href === nav.current ? "page" : undefined}>
          {p.label}
        </Link>
      ))}
      {currentInRest && (
        <Link href={currentInRest.href} aria-current="page">
          {currentInRest.label}
        </Link>
      )}
      {rest.length > 0 && (
        <Popover
          label={t("shell.morePages")}
          align="right"
          width="w-64"
          buttonClassName="inline-flex items-center gap-1 rounded-[10px] px-3 py-2 text-sm font-semibold text-ink hover:bg-[var(--kit-row)]"
          button={
            <>
              {t("shell.more")}
              <Icon name="chevronDown" size={14} />
            </>
          }
        >
          <ul className="m-0 list-none p-0">
            {rest.map((p) => (
              <li key={p.href}>
                <Link
                  href={p.href}
                  aria-current={p.href === nav.current ? "page" : undefined}
                  className="flex min-h-10 items-center rounded-lg px-3 text-sm font-medium text-ink hover:bg-muted aria-[current=page]:font-extrabold"
                >
                  {p.label}
                </Link>
              </li>
            ))}
          </ul>
        </Popover>
      )}
    </nav>
  );
}

/** A page names the last steps of its breadcrumb (an order's reference, a restaurant). */
export function SetCrumbs({ crumbs }: { crumbs: Crumb[] }) {
  const set = useContext(CrumbContext);
  const key = JSON.stringify(crumbs);
  useEffect(() => {
    set(JSON.parse(key) as Crumb[]);
    return () => set(null);
  }, [key, set]);
  return null;
}

/** The count beside a menu entry: orange for work waiting, grey for a queue, red for trouble. */
const BADGE = {
  count: "bg-[#ff9930] text-[#141414]",
  quiet: "bg-[#2a2a2a] text-white",
  alert: "bg-[#b3261e] text-white",
} as const;

/**
 * The frame round every admin page, as the portal redesign draws it
 * (Dec 2026): the dark menu of five sections with counts and the person
 * signed in at the bottom; the glass top bar with the breadcrumb, the
 * search, the platform status, the city and the alerts; then the page,
 * whose title carries the menu entry's other pages (HubSwitch).
 *
 * On a phone the menu is a drawer opened from the top bar.
 */
export function AppShell({
  brandName,
  brandDetail,
  sections,
  badges = {},
  person,
  search,
  topRight,
  below,
  children,
}: {
  brandName: string;
  brandDetail: string;
  sections: ShellSection[];
  /** Counts by page address ("/refunds": refunds waiting). */
  badges?: Record<string, number>;
  person?: { name: string; detail?: string; menu: React.ReactNode };
  search?: React.ReactNode;
  topRight?: React.ReactNode;
  below?: React.ReactNode;
  children: React.ReactNode;
}) {
  const t = useT();
  const pathname = usePathname();
  const [drawer, setDrawer] = useState(false);
  const [crumbs, setCrumbsState] = useState<Crumb[] | null>(null);
  const setCrumbs = useCallback((next: Crumb[] | null) => setCrumbsState(next), []);
  const place = placeOf(pathname, sections);

  useEffect(() => {
    if (!drawer) return;
    const onKey = (event: KeyboardEvent) => {
      if (event.key === "Escape") setDrawer(false);
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [drawer]);

  const page = place?.hub.pages.find((p) => p.href === place.href) ?? null;
  // The switcher shows on the hub's own pages, not on a record under them.
  const hubNav: HubNav =
    place && place.hub.pages.length > 1 && pathname === place.href ? { label: place.hub.label, pages: place.hub.pages, current: place.href } : null;
  const trail: Crumb[] = place
    ? [
        { label: place.section.label },
        { label: place.hub.label, href: place.hub.pages[0]!.href },
        ...(page && page.href !== place.hub.pages[0]!.href ? [{ label: page.label, href: page.href }] : []),
        // A deeper page (an order, a restaurant) adds its own name.
        ...(pathname !== place.href ? (crumbs ?? []) : []),
      ]
    : (crumbs ?? []);
  // The last step is where you are: not a link.
  const steps = trail.map((c, i) => (i === trail.length - 1 ? { label: c.label } : c));

  const menu = (
    <SideMenu
      brandName={brandName}
      brandDetail={brandDetail}
      sections={sections}
      badges={badges}
      activeHub={place?.hub.key ?? null}
      person={person}
      onFollow={() => setDrawer(false)}
    />
  );

  return (
    <CrumbContext.Provider value={setCrumbs}>
      <div className="min-h-dvh md:flex">
        <aside className="sticky top-0 hidden h-dvh w-[248px] shrink-0 flex-col gap-px overflow-y-auto bg-[#0f0f10] px-3 py-[18px] text-[#ede7e0] md:flex print:hidden">
          {menu}
        </aside>

        {drawer && (
          <div className="fixed inset-0 z-40 md:hidden print:hidden" role="dialog" aria-modal="true" aria-label={t("shell.mainNav")}>
            <button type="button" aria-label={t("shell.closeMenu")} onClick={() => setDrawer(false)} className="absolute inset-0 bg-overlay" />
            <div className="relative flex h-full w-[264px] max-w-[85vw] flex-col gap-px overflow-y-auto bg-[#0f0f10] px-3 py-[18px] text-[#ede7e0] shadow-lg">
              <button
                type="button"
                onClick={() => setDrawer(false)}
                aria-label={t("shell.closeMenu")}
                className="absolute right-2 top-2 inline-flex h-11 w-11 items-center justify-center rounded-lg text-[#bdb4aa] hover:bg-[#1a1a1b]"
              >
                <Icon name="close" />
              </button>
              {menu}
            </div>
          </div>
        )}

        <div className="flex min-w-0 flex-1 flex-col">
          <header className="sticky top-0 z-30 print:hidden">
            <div className="tl-topbar max-md:gap-2 max-md:px-3">
              <button
                type="button"
                onClick={() => setDrawer(true)}
                aria-label={t("shell.openMenu")}
                aria-expanded={drawer}
                className="inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-[10px] text-ink hover:bg-muted md:hidden"
              >
                <Icon name="burger" />
              </button>
              <nav aria-label={t("shell.breadcrumb")} className="tl-crumbs hidden max-w-[38%] shrink truncate lg:block">
                {steps.map((c, i) => (
                  <span key={`${c.label}-${i}`}>
                    {i > 0 && <span aria-hidden="true"> / </span>}
                    {c.href ? <Link href={c.href}>{c.label}</Link> : <span aria-current={i === steps.length - 1 ? "page" : undefined}>{c.label}</span>}
                  </span>
                ))}
              </nav>
              <div className="min-w-0 flex-[1_1_520px] md:max-w-[520px]">{search}</div>
              <div className="ml-auto flex shrink-0 items-center gap-2">{topRight}</div>
            </div>
            {below}
          </header>

          <main className="mx-auto flex w-full max-w-[90rem] flex-1 flex-col gap-4 px-4 py-[22px] sm:px-7 print:max-w-none print:p-0">
            <HubContext.Provider value={hubNav}>
              <div className="space-y-6">{children}</div>
            </HubContext.Provider>
          </main>
        </div>
      </div>
    </CrumbContext.Provider>
  );
}

function SideMenu({
  brandName,
  brandDetail,
  sections,
  badges,
  activeHub,
  person,
  onFollow,
}: {
  brandName: string;
  brandDetail: string;
  sections: ShellSection[];
  badges: Record<string, number>;
  activeHub: string | null;
  person?: { name: string; detail?: string; menu: React.ReactNode };
  onFollow: () => void;
}) {
  const t = useT();

  return (
    <>
      <div className="flex items-center gap-2.5 px-2 pb-3.5 pt-0.5">
        <Link href="/" aria-label={brandName} className="shrink-0" onClick={onFollow}>
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src="/brand/logo-light.png" alt="" width={46} height={38} className="h-[38px] w-auto" />
        </Link>
        <div className="min-w-0 flex-1">
          <div className="truncate text-sm font-extrabold text-snow">{brandName}</div>
          <div className="truncate text-[11px] text-[#8c847b]">{brandDetail}</div>
        </div>
      </div>
      <nav aria-label={t("shell.mainNav")} className="flex flex-col gap-px">
        {sections.map((section, index) => (
          <div key={section.label} className="flex flex-col gap-px">
            <p className={`tl-rail-section m-0 ${index === 0 ? "!pt-2" : ""}`}>{section.label}</p>
            {section.hubs.map((hub) => {
              const count = hub.pages.reduce((sum, p) => sum + (badges[p.href] ?? 0), 0);
              return (
                <Link
                  key={hub.key}
                  href={hub.pages[0]!.href}
                  aria-current={hub.key === activeHub ? "page" : undefined}
                  className="tl-rail-link"
                  onClick={onFollow}
                >
                  <Icon name={hub.icon} size={17} className="shrink-0" />
                  <span className="min-w-0 flex-1 truncate">{hub.label}</span>
                  {count > 0 && (
                    <span className={`rounded-full px-[7px] text-[11px] font-extrabold leading-[18px] tabular-nums ${BADGE[hub.tone ?? "count"]}`}>
                      {count > 99 ? "99+" : count}
                    </span>
                  )}
                </Link>
              );
            })}
          </div>
        ))}
      </nav>
      <div className="min-h-4 flex-1" />
      {person && (
        <Popover
          label={t("shell.userMenu")}
          up
          align="left"
          width="w-[224px]"
          boxClassName="relative"
          buttonClassName="flex w-full items-center gap-2.5 rounded-[14px] bg-[#1a1a1b] p-2.5 text-left hover:bg-[#232325]"
          button={
            <>
              <span aria-hidden="true" className="inline-flex h-[34px] w-[34px] shrink-0 items-center justify-center rounded-full bg-[#ff9930] text-[13px] font-extrabold text-[#141414]">
                {person.name
                  .split(/\s+/)
                  .filter(Boolean)
                  .slice(0, 2)
                  .map((p) => p[0]?.toUpperCase())
                  .join("") || "·"}
              </span>
              <span className="min-w-0 flex-1">
                <span className="block truncate text-[13px] font-bold text-snow">{person.name}</span>
                {person.detail && <span className="block truncate text-[11px] text-[#8c847b]">{person.detail}</span>}
              </span>
            </>
          }
        >
          {person.menu}
        </Popover>
      )}
    </>
  );
}
