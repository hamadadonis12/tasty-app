"use client";

import Link from "next/link";
import { usePathname } from "next/navigation";
import { useTransition } from "react";

import { switchLanguage } from "@/lib/actions";
import { initials } from "@/lib/format";
import type { Locale } from "@/lib/i18n/messages";
import { signOut } from "@/lib/session";
import { CalendarIcon, CashIcon, DriversIcon, MapIcon, TeamIcon } from "./icons";
import { useT } from "./i18n";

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
        <div className="display flex h-[34px] w-[34px] items-center justify-center rounded-[10px] bg-saffron text-[17px] text-ground">T</div>
        <div className="min-w-0">
          <div className="display text-[16px] text-white">{t("brand.name")}</div>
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
        <button
          type="button"
          className="rail-link w-full border-0 bg-transparent text-left"
          disabled={pending}
          onClick={() => start(() => switchLanguage(locale === "fr" ? "en" : "fr"))}
        >
          <span aria-hidden="true" className="w-[18px] text-center text-xs font-semibold">
            {locale === "fr" ? "EN" : "FR"}
          </span>
          {t("language.switch")}
        </button>
        <div className="flex items-center gap-2.5 rounded-xl bg-[#111e27] p-3">
          <div className="avatar h-8 w-8 bg-[#2a4252]">{initials(userName)}</div>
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
