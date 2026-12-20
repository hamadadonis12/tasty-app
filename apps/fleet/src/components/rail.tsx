"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useTransition } from "react";

import { switchLanguage } from "@/lib/actions";
import { initials } from "@/lib/format";
import { LOCALES, LOCALE_NAMES, type Locale } from "@/lib/i18n/messages";
import { signOut } from "@/lib/session";
import { CalendarIcon, CashIcon, DriversIcon, MapIcon, TeamIcon } from "./icons";
import { useT } from "./i18n";
import { ThemeSwitch } from "./theme-switch";

type Props = { fleetName: string; userName: string; roleLabel: string; isOwner: boolean; drivers: number; locale: Locale };

/** The left rail: the fleet's name, the pages, who is signed in. */
export function Rail({ fleetName, userName, roleLabel, isOwner, drivers, locale }: Props) {
  const t = useT();
  const path = usePathname();
  const [pending, start] = useTransition();

  const links = [
    { href: "/", label: t("nav.live"), icon: <MapIcon /> },
    { href: "/drivers", label: t("nav.drivers"), icon: <DriversIcon />, count: drivers },
    { href: "/shifts", label: t("nav.shifts"), icon: <CalendarIcon /> },
    ...(isOwner
      ? [
          { href: "/money", label: t("nav.money"), icon: <CashIcon /> },
          { href: "/team", label: t("nav.team"), icon: <TeamIcon /> },
        ]
      : []),
  ];

  return (
    <aside className="rail">
      <div className="flex items-center gap-2.5 px-1.5">
        {/* eslint-disable-next-line @next/next/no-img-element */}
        <img src="/brand/logo.png" alt="" width={50} height={41} className="h-[41px] w-[50px] shrink-0 [:root[data-theme=dark]_&]:hidden" />
        {/* eslint-disable-next-line @next/next/no-img-element */}
        <img src="/brand/logo-light.png" alt="" width={50} height={41} className="hidden h-[41px] w-[50px] shrink-0 [:root[data-theme=dark]_&]:block" />
        <div className="min-w-0">
          <div className="display text-[15px] text-strong">{t("brand.name")}</div>
          <div className="truncate text-xs text-ink-3">{fleetName}</div>
        </div>
      </div>

      <nav aria-label={t("nav.label")} className="flex flex-col gap-0.5">
        {links.map((link) => {
          const current = link.href === "/" ? path === "/" : path.startsWith(link.href);
          return (
            <Link key={link.href} href={link.href} className="rail-link" aria-current={current ? "page" : undefined}>
              {link.icon}
              {link.label}
              {link.count !== undefined && <span className="num ml-auto text-xs text-ink-3">{link.count}</span>}
            </Link>
          );
        })}
      </nav>

      <div className="mt-auto flex flex-col gap-2">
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
            className="w-full border-0 bg-transparent text-sm disabled:opacity-60"
          >
            {LOCALES.map((code) => (
              <option key={code} value={code}>
                {LOCALE_NAMES[code]}
              </option>
            ))}
          </select>
        </label>
        <div className="flex items-center gap-2.5 rounded-xl bg-[var(--raised)] p-3">
          <div className="avatar h-8 w-8 bg-avatar">{initials(userName)}</div>
          <div className="min-w-0 flex-1">
            <div className="truncate text-[13px] font-semibold">{userName}</div>
            <div className="truncate text-xs text-ink-3">{roleLabel}</div>
          </div>
        </div>
        <form action={signOut}>
          <button type="submit" className="rail-link w-full border-0 bg-transparent text-left">
            <span aria-hidden="true" className="w-[18px]" />
            {t("nav.signOut")}
          </button>
        </form>
      </div>
    </aside>
  );
}
