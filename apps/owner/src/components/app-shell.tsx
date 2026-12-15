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

/**
 * The frame round every page (portal design 2026).
 *
 * - A side rail with words, grouped Service / Business / Settings. Wide on a
 *   laptop; on a tablet the words sit under the icons so the order board
 *   keeps its width; on a phone it becomes a bottom bar with Today, Orders,
 *   Menu and More.
 * - A top bar: which restaurant and branch, then the store status, then
 *   sound, notifications and the person.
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
    <div className="w-full flex-1 md:flex">
      {/* The rail: words under icons on a tablet, beside them from 1280 px. */}
      <aside className="sticky top-0 hidden h-dvh w-[var(--tl-rail-compact)] shrink-0 flex-col border-r border-line bg-surface md:flex xl:w-[var(--tl-rail-wide)] print:hidden">
        <div className="flex min-h-[var(--tl-topbar-height)] items-center justify-center border-b border-line px-3 xl:justify-start xl:px-5">
          <Link href="/" className="flex min-w-0 items-center gap-2" aria-label={`${brandName}, ${brandDetail}`}>
            <span aria-hidden="true" className="h-3 w-3 shrink-0 rounded-[3px] bg-brand" />
            <span className="font-display text-lg font-semibold leading-none tracking-tight text-ink max-xl:hidden">{brandName}</span>
            <span className="font-display text-sm font-semibold leading-none text-ink xl:hidden">TL</span>
          </Link>
        </div>
        <nav aria-label={t("shell.mainNav")} className="flex-1 overflow-y-auto px-2 py-3 xl:px-3">
          {groups.map((group, index) => (
            <div key={group.label ?? index} className={index > 0 ? "mt-3 border-t border-line pt-3 xl:mt-5 xl:border-0 xl:pt-0" : ""}>
              {group.label && (
                <p className="px-3 pb-1.5 text-[0.8125rem] font-medium text-ink-subtle max-xl:sr-only">{group.label}</p>
              )}
              <ul className="space-y-0.5">
                {group.items.map((item) => (
                  <li key={item.href}>
                    <RailLink item={item} current={item.href === active} badge={badge(item.href)} />
                  </li>
                ))}
              </ul>
            </div>
          ))}
        </nav>
      </aside>

      <div className="flex min-w-0 flex-1 flex-col">
        <header className="sticky top-0 z-30 border-b border-line bg-surface print:hidden">
          <div className="flex min-h-[var(--tl-topbar-height)] items-center gap-2 px-3 sm:gap-3 sm:px-4 lg:px-6">
            <div className="flex min-w-0 flex-1 items-center gap-2 sm:gap-3">{topLeft}</div>
            <div className="flex shrink-0 items-center gap-0.5 sm:gap-1">{topRight}</div>
          </div>
          {below}
        </header>

        <main className="mx-auto w-full max-w-[90rem] flex-1 space-y-6 px-3 pb-[calc(var(--tl-bottombar-height)+1.5rem)] pt-5 sm:px-4 md:px-4 md:pb-8 lg:px-6 lg:pt-6 print:max-w-none print:p-0">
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
          <button type="button" aria-label={t("shell.closeMenu")} onClick={() => setMore(false)} className="tl-fade-in absolute inset-0 bg-[#17201b]/40" />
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
    <span className={`inline-flex min-w-5 items-center justify-center rounded-full bg-brand px-1.5 text-[0.75rem] font-semibold leading-5 text-on-primary tabular-nums ${className}`}>
      {value > 99 ? "99+" : value}
    </span>
  );
}

function RailLink({ item, current, badge }: { item: ShellItem; current: boolean; badge: number | null }) {
  return (
    <Link
      href={item.href}
      aria-current={current ? "page" : undefined}
      className={`relative flex min-h-14 flex-col items-center justify-center gap-1 rounded-control px-1 text-center text-[0.75rem] font-medium leading-tight transition-colors motion-reduce:transition-none xl:min-h-10 xl:flex-row xl:justify-start xl:gap-3 xl:px-3 xl:text-left xl:text-[0.9375rem] ${
        current ? "bg-brand-soft text-ink" : "text-ink-muted hover:bg-muted hover:text-ink"
      }`}
    >
      {current && <span aria-hidden="true" className="absolute inset-y-2 left-0 w-[3px] rounded-r bg-brand" />}
      <Icon name={item.icon} size={20} className={`shrink-0 ${current ? "text-brand-text" : ""}`} />
      <span className="w-full truncate xl:w-auto xl:flex-1">{item.label}</span>
      {badge !== null && <Count value={badge} className="absolute right-1.5 top-1.5 xl:static" />}
    </Link>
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
