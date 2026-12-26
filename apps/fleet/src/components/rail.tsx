"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useEffect, useRef, useState, useTransition } from "react";

import { switchLanguage } from "@/lib/actions";
import { clock, initials } from "@/lib/format";
import { LOCALES, LOCALE_NAMES, type Locale } from "@/lib/i18n/messages";
import { signOut } from "@/lib/session";
import type { Sidebar } from "@/lib/types";
import { CalendarIcon, CardIcon, MotoIcon, PeopleIcon, PinIcon } from "./icons";
import { useT } from "./i18n";
import { ThemeSwitch } from "./theme-switch";

type Props = {
  fleetName: string;
  cityName: string | null;
  timezone: string;
  userName: string;
  roleLabel: string;
  role: "owner" | "dispatcher" | "accountant";
  sidebar: Sidebar | null;
  locale: Locale;
};

/**
 * The side bar of the approved design: the company, today's pages and the
 * business pages with what waits on each, who is on shift now against the
 * plan, and the person signed in (theme, language and sign out under it).
 */
export function Rail({ fleetName, cityName, timezone, userName, roleLabel, role, sidebar, locale }: Props) {
  const t = useT();
  const path = usePathname();
  const [pending, start] = useTransition();
  const [menu, setMenu] = useState(false);
  const menuRef = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!menu) return;
    const away = (event: MouseEvent) => {
      if (menuRef.current && !menuRef.current.contains(event.target as Node)) setMenu(false);
    };
    document.addEventListener("mousedown", away);
    return () => document.removeEventListener("mousedown", away);
  }, [menu]);

  const badges = sidebar?.badges;
  const today = role === "accountant" ? [] : [
    { href: "/", label: t("nav.live"), icon: <PinIcon />, badge: badges?.live, tone: "red" },
    { href: "/drivers", label: t("nav.drivers"), icon: <MotoIcon />, badge: badges?.drivers, tone: "orange" },
    { href: "/shifts", label: t("nav.shifts"), icon: <CalendarIcon size={17} />, badge: badges?.shifts, tone: "orange" },
  ];
  const business = [
    ...(role !== "dispatcher" ? [{ href: "/money", label: t("nav.money"), icon: <CardIcon />, badge: badges?.money, tone: "grey" }] : []),
    ...(role === "owner" ? [{ href: "/team", label: t("nav.team"), icon: <PeopleIcon />, badge: undefined, tone: "grey" }] : []),
  ];
  const onShift = sidebar?.on_shift;
  const percent = onShift && onShift.planned > 0 ? Math.min(100, Math.round((onShift.now * 100) / onShift.planned)) : 0;

  const link = (item: (typeof today)[number]) => {
    const current = item.href === "/" ? path === "/" : path.startsWith(item.href);
    const colours: Record<string, React.CSSProperties> = {
      red: { background: "#B3261E", color: "#fff" },
      orange: { background: "#FF9930", color: "#141414" },
      grey: { background: "#2A2A2A", color: "#fff" },
    };
    return (
      <Link key={item.href} href={item.href} className="rail-link" aria-current={current ? "page" : undefined}>
        {item.icon}
        <span className="flex-1">{item.label}</span>
        {item.badge !== undefined && item.badge > 0 && (
          <span className="rail-badge num" style={colours[item.tone]}>
            {item.badge}
          </span>
        )}
      </Link>
    );
  };

  return (
    <aside className="rail theme-dark" aria-label={t("nav.label")}>
      <div className="flex items-center gap-2.5 px-2 pt-0.5 pb-3.5">
        {/* eslint-disable-next-line @next/next/no-img-element */}
        <img src="/brand/logo-light.png" alt={t("brand.name")} width={46} height={38} className="h-[38px] w-auto shrink-0" />
        <div className="min-w-0 flex-1">
          <div className="truncate text-[14px] font-extrabold text-white">{fleetName}</div>
          <div className="truncate text-[11px] text-[#8C847B]">{cityName ? t("rail.companyIn", { city: cityName }) : t("rail.company")}</div>
        </div>
      </div>

      <nav className="flex flex-col gap-px">
        {today.length > 0 && <div className="rail-section">{t("rail.today")}</div>}
        {today.map(link)}
        {business.length > 0 && <div className="rail-section">{t("rail.business")}</div>}
        {business.map(link)}
      </nav>

      {onShift && onShift.planned > 0 && (
        <div className="rail-box mx-1.5 mt-3.5">
          <div className="text-[11px] font-bold text-[#8C847B]">{t("rail.onShiftNow")}</div>
          <div className="mt-0.5 flex items-baseline gap-1.5">
            <span className="num text-[24px] font-extrabold text-white">{onShift.now}</span>
            <span className="text-[12px] text-[#BDB4AA]">{t("rail.ofPlanned", { count: onShift.planned })}</span>
          </div>
          <div className="mt-2 h-1.5 rounded-full bg-[#2A2A2A]">
            <div className="h-full rounded-full bg-[#FF9930]" style={{ width: `${percent}%` }} />
          </div>
          {onShift.ask_more && (
            <div className="mt-1.5 text-[11px] text-[#FFB866]">
              {t("rail.askMore", { count: onShift.ask_more.drivers, time: clock(onShift.ask_more.by, timezone) })}
            </div>
          )}
        </div>
      )}

      <div className="flex-1" />

      <div className="relative" ref={menuRef}>
        {menu && (
          <div className="rail-box absolute right-0 bottom-[64px] left-0 flex flex-col gap-2 shadow-2xl" role="menu">
            <ThemeSwitch />
            <label className="rail-link w-full">
              <span className="sr-only">{t("language.switch")}</span>
              <select
                value={locale}
                disabled={pending}
                onChange={(event) => {
                  const next = event.target.value;
                  start(() => switchLanguage(next));
                }}
                className="w-full border-0 bg-transparent text-sm text-inherit disabled:opacity-60"
              >
                {LOCALES.map((code) => (
                  <option key={code} value={code}>
                    {LOCALE_NAMES[code]}
                  </option>
                ))}
              </select>
            </label>
            <form action={signOut}>
              <button type="submit" className="rail-link w-full border-0 bg-transparent text-left">
                {t("nav.signOut")}
              </button>
            </form>
          </div>
        )}
        <button
          type="button"
          className="rail-box flex w-full cursor-pointer items-center gap-2.5 border-0 p-2.5 text-left"
          aria-expanded={menu}
          aria-haspopup="menu"
          onClick={() => setMenu((open) => !open)}
        >
          <span className="flex h-[34px] w-[34px] shrink-0 items-center justify-center rounded-full bg-[#FF9930] text-[13px] font-extrabold text-[#141414]">{initials(userName)}</span>
          <span className="min-w-0 flex-1">
            <span className="block truncate text-[13px] font-bold text-white">{userName}</span>
            <span className="block truncate text-[11px] text-[#8C847B]">{roleLabel}</span>
          </span>
        </button>
      </div>
    </aside>
  );
}
