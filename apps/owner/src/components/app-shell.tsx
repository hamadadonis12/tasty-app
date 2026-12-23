"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useEffect, useState, useSyncExternalStore } from "react";

import { useT } from "@/components/i18n-provider";
import { Icon, type IconName } from "@/components/icons";
import { activeHref } from "@/lib/active-nav";
import { readPending, readPendingOnServer, subscribePending } from "@/lib/pending-store";

export type ShellItem = {
  href: string;
  label: string;
  icon: IconName;
  /** Other addresses that light this entry up (the Menu entry for /menus, /menu-table…). */
  also?: string[];
};
export type ShellGroup = { label: string | null; items: ShellItem[] };

/** The entries kept on a phone's bottom bar; everything else is under "More". */
const PHONE_BAR = ["/", "/orders", "/menu"];

/** The store's own pages, under one "Store" tab on a computer or tablet. */
export const STORE_PAGES = ["/hours", "/listing", "/integrations", "/compliance", "/setup"];

/**
 * The frame round every page (portal design 2027).
 *
 * - A dark side menu on a computer or tablet (portal redesign, Dec 2026):
 *   the logo and restaurant, then every page with its icon, grouped.
 * - A slim bar above the page: which branch, then the store status, sound,
 *   notifications and the person.
 * - On a phone the tabs become a bottom bar with Today, Orders, Menu and More.
 *
 * Every target is at least 40 px, for fingers in a kitchen.
 */
export function AppShell({
  brandName,
  brandDetail,
  groups,
  topLeft,
  topRight,
  below,
  children,
}: {
  brandName: string;
  brandDetail: string;
  /** No longer shown: every page has its own entry in the side menu. */
  storeLabel?: string;
  groups: ShellGroup[];
  topLeft?: React.ReactNode;
  topRight?: React.ReactNode;
  below?: React.ReactNode;
  children: React.ReactNode;
}) {
  const t = useT();
  const pathname = usePathname();
  const [more, setMore] = useState(false);
  const pending = useSyncExternalStore(subscribePending, readPending, readPendingOnServer).length;

  const all = groups.flatMap((g) => g.items);
  const routes = all.flatMap((i) => [i.href, ...(i.also ?? [])]);
  const route = activeHref(pathname, routes);
  const active = route === null ? null : (all.find((i) => i.href === route || i.also?.includes(route))?.href ?? null);

  useEffect(() => {
    if (!more) return;
    const onKey = (event: KeyboardEvent) => {
      if (event.key === "Escape") setMore(false);
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [more]);

  const badge = (href: string) => (href === "/orders" && pending > 0 ? pending : null);
  const phoneItems = PHONE_BAR.map((href) => all.find((i) => i.href === href)).filter((i): i is ShellItem => Boolean(i));

  return (
    <div className="flex w-full flex-1">
      {/* Computers and tablets: the dark side menu of the portal redesign (Dec 2026). */}
      <aside
        aria-label={t("shell.mainNav")}
        className="sticky top-0 hidden h-dvh w-[var(--tl-rail-wide)] shrink-0 flex-col overflow-y-auto bg-[#141414] px-3 py-5 text-[#ede7e0] md:flex print:hidden"
      >
        <Link href="/" className="flex items-center gap-2.5 px-2 pb-5" aria-label={`${brandName}, ${brandDetail}`}>
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src="/brand/logo-light.png" alt="" width={48} height={40} className="h-10 w-12" />
          <span className="min-w-0">
            <span className="block truncate text-[0.9375rem] font-bold text-white">{brandName}</span>
            <span className="block truncate text-xs text-[#a39a90]">{brandDetail}</span>
          </span>
        </Link>
        <nav className="flex flex-col gap-4">
          {groups.map((group, index) => (
            <div key={group.label ?? index}>
              {group.label && <p className="px-3 pb-1 text-[0.75rem] font-medium text-[#8c847b]">{group.label}</p>}
              <ul className="flex flex-col gap-0.5">
                {group.items.map((item) => {
                  const current = item.href === active;
                  const count = badge(item.href);
                  return (
                    <li key={item.href}>
                      <Link
                        href={item.href}
                        aria-current={current ? "page" : undefined}
                        className={`flex min-h-10 items-center gap-2.5 rounded-control px-3 text-sm transition-colors motion-reduce:transition-none ${
                          current ? "bg-[#2a2a2a] font-bold text-white" : "font-medium text-[#c9c0b6] hover:bg-[#1f1f1f] hover:text-white"
                        }`}
                      >
                        <Icon name={item.icon} size={18} className="shrink-0" />
                        <span className="min-w-0 flex-1 truncate">{item.label}</span>
                        {count !== null && <Count value={count} />}
                      </Link>
                    </li>
                  );
                })}
              </ul>
            </div>
          ))}
        </nav>
      </aside>

      <div className="flex min-w-0 flex-1 flex-col">
        <header className="sticky top-0 z-30 border-b border-line bg-paper/95 backdrop-blur print:hidden">
          <div className="flex min-h-16 items-center gap-3 px-3 sm:px-4 lg:gap-5 lg:px-6">
            <Link href="/" className="flex shrink-0 items-center md:hidden" aria-label={`${brandName}, ${brandDetail}`}>
              {/* eslint-disable-next-line @next/next/no-img-element */}
              <img src="/brand/logo.png" alt="" width={48} height={40} className="h-10 w-12 dark:hidden" />
              {/* eslint-disable-next-line @next/next/no-img-element */}
              <img src="/brand/logo-light.png" alt="" width={48} height={40} className="hidden h-10 w-12 dark:block" />
            </Link>
            <div className="flex min-w-0 items-center gap-2 sm:gap-3">{topLeft}</div>
            <div className="ml-auto flex shrink-0 items-center gap-0.5 sm:gap-1">{topRight}</div>
          </div>
          {below}
        </header>

        <main className="mx-auto w-full max-w-[90rem] flex-1 space-y-6 px-3 pb-[calc(var(--tl-bottombar-height)+1.5rem)] pt-5 sm:px-4 md:px-6 md:pb-8 lg:px-8 lg:pt-7 print:max-w-none print:p-0">
          {children}
        </main>
      </div>

      {/* Phones: a bottom bar with the three pages used all service long, and More. */}
      <nav
        aria-label={t("shell.mainNav")}
        className="fixed inset-x-0 bottom-0 z-40 grid h-[var(--tl-bottombar-height)] grid-cols-4 border-t border-line bg-surface pb-[env(safe-area-inset-bottom)] md:hidden print:hidden"
      >
        {phoneItems.map((item) => (
          <BarLink key={item.href} item={item} current={item.href === active} badge={badge(item.href)} />
        ))}
        <button
          type="button"
          onClick={() => setMore(true)}
          aria-expanded={more}
          className={`flex flex-col items-center justify-center gap-0.5 text-[0.75rem] font-medium ${
            active !== null && !PHONE_BAR.includes(active) ? "text-brand-text" : "text-ink-muted"
          }`}
        >
          <Icon name="burger" />
          {t("shell.more")}
        </button>
      </nav>

      {more && (
        <div className="fixed inset-0 z-50 md:hidden print:hidden" role="dialog" aria-modal="true" aria-label={t("shell.mainNav")}>
          <button type="button" aria-label={t("shell.closeMenu")} onClick={() => setMore(false)} className="tl-fade-in absolute inset-0 bg-black/40" />
          <div
            className="tl-sheet-in absolute inset-x-0 bottom-0 max-h-[85dvh] overflow-y-auto rounded-t-sheet border-t border-line bg-surface px-3 pb-[calc(env(safe-area-inset-bottom)+0.75rem)] pt-2 shadow-lg"
            onClick={(e) => {
              if ((e.target as HTMLElement).closest("a")) setMore(false);
            }}
          >
            <div className="flex items-center justify-between px-2 py-1">
              <p className="font-display text-lg font-semibold">{brandName}</p>
              <button
                type="button"
                onClick={() => setMore(false)}
                aria-label={t("shell.closeMenu")}
                className="inline-flex h-10 w-10 items-center justify-center rounded-control text-ink-muted hover:bg-muted"
              >
                <Icon name="close" />
              </button>
            </div>
            {groups.map((group, index) => (
              <div key={group.label ?? index} className="mt-2">
                {group.label && <p className="px-3 pb-1 text-[0.8125rem] font-medium text-ink-subtle">{group.label}</p>}
                <ul className="grid grid-cols-2 gap-1">
                  {group.items.map((item) => (
                    <li key={item.href}>
                      <Link
                        href={item.href}
                        aria-current={item.href === active ? "page" : undefined}
                        className={`flex min-h-11 items-center gap-3 rounded-control px-3 text-[0.9375rem] font-medium ${
                          item.href === active ? "bg-brand-soft text-brand-text" : "text-ink hover:bg-muted"
                        }`}
                      >
                        <Icon name={item.icon} size={18} className="shrink-0" />
                        <span className="truncate">{item.label}</span>
                      </Link>
                    </li>
                  ))}
                </ul>
              </div>
            ))}
          </div>
        </div>
      )}
    </div>
  );
}

function Count({ value, className = "" }: { value: number; className?: string }) {
  return (
    <span className={`inline-flex min-w-5 items-center justify-center rounded-full bg-brand px-1.5 text-[0.75rem] font-bold leading-5 text-on-brand tabular-nums ${className}`}>
      {value > 99 ? "99+" : value}
    </span>
  );
}

function BarLink({ item, current, badge }: { item: ShellItem; current: boolean; badge: number | null }) {
  return (
    <Link
      href={item.href}
      aria-current={current ? "page" : undefined}
      className={`relative flex flex-col items-center justify-center gap-0.5 text-[0.75rem] font-medium ${current ? "text-brand-text" : "text-ink-muted"}`}
    >
      {current && <span aria-hidden="true" className="absolute inset-x-6 top-0 h-[3px] rounded-b bg-brand" />}
      <span className="relative">
        <Icon name={item.icon} />
        {badge !== null && <Count value={badge} className="absolute -right-3 -top-2" />}
      </span>
      <span className="max-w-full truncate px-1">{item.label}</span>
    </Link>
  );
}
