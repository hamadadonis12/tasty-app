"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useEffect, useState, useSyncExternalStore } from "react";

import { useT } from "@/components/i18n-provider";
import { Icon, type IconName } from "@/components/icons";
import { activeHref } from "@/lib/active-nav";

export type ShellItem = { href: string; label: string; icon: IconName };
export type ShellGroup = { label: string | null; icon?: IconName; items: ShellItem[] };

/*
 * Wide or narrow menu, remembered on this computer. Nothing stored means
 * "decide by screen": narrow (icons only) on a kitchen tablet or small
 * laptop, wide from 1280 px.
 */
const KEY = "tastylife.sidebar";
const listeners = new Set<() => void>();

function readMode(): "auto" | "narrow" | "wide" {
  try {
    const value = window.localStorage.getItem(KEY);
    return value === "narrow" || value === "wide" ? value : "auto";
  } catch {
    return "auto";
  }
}

function subscribeMode(listener: () => void) {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

function writeMode(value: "narrow" | "wide") {
  try {
    window.localStorage.setItem(KEY, value);
  } catch {
    // Private browsing: the choice lasts until the page is reloaded.
  }
  listeners.forEach((listener) => listener());
}

/**
 * The frame round every page: a menu down the left, grouped by area, that
 * folds to icons; a bar across the top for the controls that apply to the
 * whole portal; and the page itself.
 *
 * On a phone the menu is a drawer opened from the top bar. On a tablet it
 * starts as icons, so the order board keeps the width it needs. Every target
 * is at least 44 px tall, for fingers in a kitchen.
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
  const mode = useSyncExternalStore(subscribeMode, readMode, () => "auto" as const);
  const [drawer, setDrawer] = useState(false);
  const active = activeHref(pathname, groups.flatMap((g) => g.items.map((i) => i.href)));

  useEffect(() => {
    if (!drawer) return;
    const onKey = (event: KeyboardEvent) => {
      if (event.key === "Escape") setDrawer(false);
    };
    window.addEventListener("keydown", onKey);
    return () => window.removeEventListener("keydown", onKey);
  }, [drawer]);

  const narrowNow = () =>
    mode === "narrow" || (mode === "auto" && !window.matchMedia("(min-width: 1280px)").matches);

  const asideWidth = {
    auto: "md:w-[var(--tl-sidebar-collapsed)] xl:w-[var(--tl-sidebar-width)]",
    narrow: "md:w-[var(--tl-sidebar-collapsed)]",
    wide: "md:w-[var(--tl-sidebar-width)]",
  }[mode];

  return (
    <div className="min-h-screen md:flex">
      <aside
        className={`sticky top-0 hidden h-screen shrink-0 flex-col bg-[var(--tl-nav-bg)] text-[var(--tl-nav-text)] transition-[width] duration-150 md:flex print:hidden ${asideWidth}`}
      >
        <SidebarBody brandName={brandName} brandDetail={brandDetail} groups={groups} active={active} mode={mode} />
        <div className="border-t border-[var(--tl-nav-line)] p-2">
          <button
            type="button"
            onClick={() => writeMode(narrowNow() ? "wide" : "narrow")}
            className="flex min-h-11 w-full items-center gap-3 rounded-lg px-3 text-sm text-[var(--tl-nav-text)] hover:bg-[var(--tl-nav-hover)] hover:text-[var(--tl-nav-strong)]"
          >
            <Icon name={mode === "narrow" ? "chevronsRight" : "chevronsLeft"} className={mode === "auto" ? "max-xl:rotate-180" : ""} />
            <span className={labelClass(mode)}>{t("shell.collapse")}</span>
            <span className="sr-only">{t("shell.expand")}</span>
          </button>
        </div>
      </aside>

      {drawer && (
        <div className="fixed inset-0 z-40 md:hidden print:hidden" role="dialog" aria-modal="true" aria-label={t("shell.mainNav")}>
          <button
            type="button"
            aria-label={t("shell.closeMenu")}
            onClick={() => setDrawer(false)}
            className="absolute inset-0 bg-overlay"
          />
          <div className="relative flex h-full w-72 max-w-[85vw] flex-col bg-[var(--tl-nav-bg)] text-[var(--tl-nav-text)] shadow-lg" onClick={(e) => {
            if ((e.target as HTMLElement).closest("a")) setDrawer(false);
          }}>
            <button
              type="button"
              onClick={() => setDrawer(false)}
              aria-label={t("shell.closeMenu")}
              className="absolute right-2 top-2 inline-flex h-11 w-11 items-center justify-center rounded-lg text-[var(--tl-nav-text)] hover:bg-[var(--tl-nav-hover)]"
            >
              <Icon name="close" />
            </button>
            <SidebarBody brandName={brandName} brandDetail={brandDetail} groups={groups} active={active} mode="wide" />
          </div>
        </div>
      )}

      <div className="flex min-w-0 flex-1 flex-col">
        <header className="sticky top-0 z-30 border-b border-line bg-surface/95 backdrop-blur print:hidden">
          <div className="flex min-h-[var(--tl-topbar-height)] items-center gap-2 px-3 py-2 sm:px-6">
            <button
              type="button"
              onClick={() => setDrawer(true)}
              aria-label={t("shell.openMenu")}
              aria-expanded={drawer}
              className="inline-flex h-11 w-11 items-center justify-center rounded-lg text-black/70 hover:bg-muted md:hidden"
            >
              <Icon name="burger" />
            </button>
            <div className="flex min-w-0 flex-1 items-center">{topLeft}</div>
            <div className="flex shrink-0 items-center gap-1 sm:gap-2">{topRight}</div>
          </div>
          {below}
        </header>

        <main className="mx-auto w-full max-w-[90rem] flex-1 space-y-6 px-4 py-7 sm:px-6 lg:px-8 print:max-w-none print:p-0">
          {children}
        </main>
      </div>
    </div>
  );
}

function labelClass(mode: "auto" | "narrow" | "wide") {
  return { auto: "truncate max-xl:sr-only", narrow: "sr-only", wide: "truncate" }[mode];
}

function SidebarBody({
  brandName,
  brandDetail,
  groups,
  active,
  mode,
}: {
  brandName: string;
  brandDetail: string;
  groups: ShellGroup[];
  active: string | null;
  mode: "auto" | "narrow" | "wide";
}) {
  const t = useT();
  const heading = { auto: "max-xl:hidden", narrow: "hidden", wide: "" }[mode];
  const rule = { auto: "xl:hidden", narrow: "", wide: "hidden" }[mode];
  // Sections fold (portal design 2027): the one holding this page starts open.
  const holding = groups.findIndex((g) => g.items.some((i) => i.href === active));
  // Folded or unfolded by hand; otherwise only the section holding this page is open.
  const [chosen, setChosen] = useState<Map<number, boolean>>(() => new Map());
  const isOpen = (index: number) => chosen.get(index) ?? index === holding;
  const toggle = (index: number) => setChosen((now) => new Map(now).set(index, !isOpen(index)));

  return (
    <>
      <div className="flex min-h-[4.5rem] items-center px-4">
        <Link href="/" className="flex min-w-0 items-center gap-2.5">
          {/* eslint-disable-next-line @next/next/no-img-element */}
          <img src="/brand/logo-light.png" alt="TastyLife" width={52} height={43} className="h-[43px] w-[52px] shrink-0" />
          <span className={`min-w-0 leading-tight ${labelClass(mode)}`}>
            <span className="block truncate text-sm font-semibold text-[var(--tl-nav-strong)]">{brandDetail}</span>
            <span className="block truncate text-xs text-[var(--tl-nav-heading)]">{brandName}</span>
          </span>
        </Link>
      </div>
      <nav aria-label={t("shell.mainNav")} className="flex-1 overflow-y-auto px-2 pb-3">
        {groups.map((group, index) => {
          const folded = group.label !== null && !isOpen(index);
          const listId = `nav-group-${index}`;
          return (
            <div key={group.label ?? index} className={index > 0 ? "mt-1" : ""}>
              {group.label && (
                <button
                  type="button"
                  onClick={() => toggle(index)}
                  aria-expanded={!folded}
                  aria-controls={listId}
                  className={`flex min-h-10 w-full items-center gap-3 rounded-lg px-3 text-left text-[13px] font-semibold hover:bg-[var(--tl-nav-hover)] ${
                    folded ? "text-[var(--tl-nav-text)]" : "text-[var(--tl-nav-strong)]"
                  } ${heading}`}
                >
                  {group.icon && <Icon name={group.icon} className="shrink-0 opacity-80" />}
                  <span className="flex-1 truncate">{group.label}</span>
                  <Icon name="chevronDown" className={`h-3.5 w-3.5 shrink-0 text-[var(--tl-nav-heading)] transition-transform ${folded ? "-rotate-90" : ""}`} />
                </button>
              )}
              {index > 0 && <hr className={`mx-3 my-2 border-[var(--tl-nav-line)] ${rule}`} />}
              <ul id={listId} className={`space-y-0.5 pb-1 ${folded ? `${heading === "" ? "hidden" : "xl:hidden"}` : ""}`}>
                {group.items.map((item) => {
                  const current = item.href === active;
                  return (
                    <li key={item.href}>
                      <Link
                        href={item.href}
                        aria-current={current ? "page" : undefined}
                        title={item.label}
                        className={`flex min-h-10 items-center gap-3 rounded-lg px-3 text-[13.5px] transition-colors ${
                          current
                            ? "bg-[#232325] font-semibold text-white shadow-[inset_3px_0_0_var(--tl-brand)]"
                            : "text-[var(--tl-nav-text)] hover:bg-[var(--tl-nav-hover)] hover:text-[var(--tl-nav-strong)]"
                        }`}
                      >
                        <Icon name={item.icon} className={`shrink-0 ${current ? "" : "opacity-70"}`} />
                        <span className={labelClass(mode)}>{item.label}</span>
                      </Link>
                    </li>
                  );
                })}
              </ul>
            </div>
          );
        })}
      </nav>
    </>
  );
}
