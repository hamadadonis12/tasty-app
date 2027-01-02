import Link from "next/link";
import { redirect } from "next/navigation";

import { AppShell, type ShellSection } from "@/components/app-shell";
import { CitySwitcher, SystemStatus } from "@/components/top-bar-items";
import { TopSearch } from "@/components/top-search";
import { LanguageSwitcher } from "@/components/language-switcher";
import { ThemeSwitcher } from "@/components/theme-switcher";
import { NotificationMenu, type Notice } from "@/components/menus";
import { IdleSignOut } from "@/components/idle-sign-out";
import { LiveRefresh } from "@/components/live-refresh";
import { SignOutButton } from "@/components/sign-out-button";
import { api, sessionToken } from "@/lib/api";
import { shortDate } from "@/lib/format";
import { currentUser, requireSession } from "@/lib/session";
import { getLocale, getT } from "@/lib/i18n/server";
import { signoutUrl } from "@/lib/signout-proof";
import { cityQuery } from "@/lib/city";
import { hubsFor } from "@/lib/hubs";

/**
 * The console shell.
 *
 * The session is checked here rather than in each page, so a route added later
 * cannot be reachable by forgetting a call. The backend checks it again on
 * every request - this redirect is a convenience, not the control.
 */
export default async function ConsoleLayout({ children }: { children: React.ReactNode }) {
  const t = await getT();
  await requireSession();

  const user = await currentUser();

  // Any account type could sign in and see the console's shell (audit
  // NF-142). The API refuses every admin call anyway; this ends the session.
  if (user !== null && user.role !== "tastylife_admin") {
    redirect(signoutUrl("denied", await sessionToken()));
  }

  // Closed until two-factor is on, when the server requires it. The API
  // refuses these pages regardless; this sends the person where they can fix
  // it instead of to a wall of errors.
  if (user?.two_factor_required && !user.two_factor_enabled) {
    redirect("/security");
  }

  // "Request access" requests waiting for a decision (docs/ops/admin-vpn.md),
  // shown to the administrators who decide. Never stops the page.
  const waitingRequests = user?.permissions.includes("admin.network.manage")
    ? await api<{ count: number }>("/admin/network/waiting").then((data) => data?.count ?? 0, () => 0)
    : 0;

  const locale = await getLocale();
  /*
   * Only the pages this account may open (staging report, finding 3). When
   * the account could not be read - the request limit, the API restarting -
   * the menu used to show every page, each of which then said "You do not
   * have access to this". Now it shows none, and says why.
   */
  const sections: ShellSection[] = hubsFor(user?.permissions ?? null).map((section) => ({
    label: t(section.label),
    hubs: section.hubs.map((hub) => ({
      key: hub.key,
      label: t(hub.label),
      icon: hub.icon,
      tone: hub.tone,
      pages: hub.pages.map((page) => ({ href: page.href, label: t(page.label) })),
    })),
  }));

  // The frame's counts, status and cities (GET /admin/shell). Never stops the page.
  type Shell = { badges: Record<string, number>; status: string; cities: { id: string; name: string }[]; city: string | null; all_cities_allowed: boolean };
  const read = user === null ? null : await api<Shell>(`/admin/shell${await cityQuery()}`).catch(() => null);
  const shell = read && Array.isArray(read.cities) ? read : null;
  const cityName = shell?.cities.find((c) => c.id === shell.city)?.name ?? (shell?.cities.length === 1 ? shell.cities[0]!.name : null);
  const canStatus = user?.permissions.includes("admin.status_page.manage") ?? false;

  const notices: Notice[] = [];
  if (waitingRequests > 0) notices.push({ href: "/network", text: t("network.waitingNotice", { count: waitingRequests }), tone: "info" });
  if (user?.two_factor_grace_ends_at && !user.two_factor_enabled) {
    notices.push({
      href: "/account-security",
      text: t("security.graceReminder", { date: shortDate(user.two_factor_grace_ends_at, locale) }),
      tone: "warn",
    });
  }

  return (
    <AppShell
      brandName={t("shell.adminConsole")}
      brandDetail={t("shell.cityLine", { city: cityName ?? t("city.all") })}
      sections={sections}
      badges={shell?.badges ?? {}}
      person={{
        name: user?.name ?? t("src_layout.admin"),
        detail: user?.role_label,
        menu: (
          <div className="space-y-2 p-1">
            <Link href="/account-security" className="flex min-h-10 items-center gap-2 rounded-[10px] px-2 text-sm hover:bg-muted">
              {t("security.title")}
            </Link>
            <ThemeSwitcher />
            <LanguageSwitcher />
            <SignOutButton />
          </div>
        ),
      }}
      search={<TopSearch pages={sections.flatMap((s) => s.hubs.flatMap((h) => h.pages))} />}
      topRight={
        <>
          <span className="sr-only">
            <LiveRefresh />
          </span>
          <IdleSignOut />
          <SystemStatus overall={shell?.status ?? null} href={canStatus ? "/status-page" : null} />
          {shell && <CitySwitcher cities={shell.cities} city={shell.city} allAllowed={shell.all_cities_allowed} />}
          <NotificationMenu notices={notices} />
        </>
      }
      below={
        <>
          {user === null && (
            <div role="alert" className="border-t border-red-200 bg-red-50 px-4 py-2 text-sm text-red-900 sm:px-6">
              {t("menu.accountUnreadable")}
            </div>
          )}

          {/* Two-step sign-in is required, and this account is in its grace
              period (audit G-69): a reminder with the date it ends. */}
          {user?.two_factor_grace_ends_at && !user.two_factor_enabled && (
            <div role="status" className="border-t border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900 sm:px-6">
              <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                <span>{t("security.graceReminder", { date: shortDate(user.two_factor_grace_ends_at, locale) })}</span>
                <Link href="/account-security" className="font-medium underline">
                  {t("security.turnOnNow")}
                </Link>
              </div>
            </div>
          )}

          {waitingRequests > 0 && (
            <div role="status" className="border-t border-sky-200 bg-sky-50 px-4 py-2 text-sm text-sky-900 sm:px-6">
              <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                <span>{t("network.waitingNotice", { count: waitingRequests })}</span>
                <Link href="/network" className="font-medium underline">
                  {t("network.decideNow")}
                </Link>
              </div>
            </div>
          )}
        </>
      }
    >
      {children}
    </AppShell>
  );
}
