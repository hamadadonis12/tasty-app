import Link from "next/link";
import { redirect } from "next/navigation";

import { AppShell, type ShellGroup } from "@/components/app-shell";
import type { IconName } from "@/components/icons";
import { LanguageSwitcher } from "@/components/language-switcher";
import { ThemeSwitcher } from "@/components/theme-switcher";
import { NotificationMenu, UserMenu, type Notice } from "@/components/menus";
import { PageSearch } from "@/components/page-search";
import { IdleSignOut } from "@/components/idle-sign-out";
import { LiveRefresh } from "@/components/live-refresh";
import { SignOutButton } from "@/components/sign-out-button";
import { api, sessionToken } from "@/lib/api";
import { shortDate } from "@/lib/format";
import { currentUser, requireSession } from "@/lib/session";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";
import { signoutUrl } from "@/lib/signout-proof";
import { menuFor } from "@/lib/menu";

/**
 * Each page, the permission it needs (audit AP-06), and its area of the menu.
 *
 * Grouped as the portal redesign (Dec 2026) draws it: what is happening now,
 * the drivers and deliveries, restaurants, customers, the business, and the
 * platform. Every page that was in the menu still is; only its place moved.
 */
const NAV: { group: MessageKey | null; items: { href: string; label: MessageKey; icon: IconName; needs: string | string[] }[] }[] = [
  {
    group: "group.operations",
    items: [
      { href: "/", label: "src_layout.overview", icon: "home", needs: "admin.dashboard.view" },
      { href: "/orders", label: "orders.title", icon: "orders", needs: "admin.order.view" },
      // Every refund in one place (portal redesign; was Finance > payments owed back).
      { href: "/refunds", label: "nav.refunds", icon: "wallet", needs: "admin.finance.manage" },
      { href: "/support/chats", label: "nav.supportChat", icon: "message", needs: "admin.support.manage" },
      { href: "/support", label: "ops.support", icon: "help", needs: "admin.support.manage" },
      { href: "/disputes", label: "ops.disputes", icon: "scale", needs: "admin.dispute.manage" },
    ],
  },
  {
    // One home for logistics in this console: fleets run their own drivers in the fleet portal.
    group: "group.logistics",
    items: [
      { href: "/live-map", label: "nav.liveMap", icon: "map", needs: "admin.delivery.view" },
      { href: "/dispatch", label: "nav.dispatch", icon: "list", needs: "admin.dispatch.view" },
      { href: "/deliveries", label: "src_layout.deliveries", icon: "truck", needs: "admin.delivery.view" },
      { href: "/delivery-failures", label: "nav.failures", icon: "alert", needs: "admin.delivery.view" },
      { href: "/drivers", label: "src_layout.drivers", icon: "user", needs: "admin.driver.view" },
      { href: "/drivers/documents", label: "nav.documents", icon: "file", needs: "admin.driver.view" },
      { href: "/drivers/agreements", label: "nav.driverTerms", icon: "file", needs: "admin.driver.view" },
      { href: "/drivers/payout-accounts", label: "nav.payoutAccounts", icon: "card", needs: "admin.driver.view" },
      { href: "/fleets", label: "nav.fleets", icon: "truck", needs: "admin.fleet.manage" },
    ],
  },
  {
    group: "group.restaurants",
    items: [
      { href: "/restaurants", label: "src_layout.restaurants", icon: "store", needs: "admin.restaurant.manage" },
      { href: "/applications", label: "nav.applications", icon: "file", needs: "admin.restaurant.manage" },
      { href: "/restaurant-kyc", label: "nav.restaurantKyc", icon: "file", needs: "admin.restaurant.status" },
      { href: "/catalogue", label: "ops.catalogue", icon: "menu", needs: "admin.catalogue.manage" },
      { href: "/offers", label: "nav.restaurantOffers", icon: "tag", needs: "admin.promotion.manage" },
      { href: "/reviews", label: "nav.reportedReviews", icon: "message", needs: "admin.catalogue.manage" },
      // Till (POS) connections and their webhooks (docs/integrations/pos-api.md).
      { href: "/integrations", label: "nav.integrations", icon: "plug", needs: "admin.partner.manage" },
    ],
  },
  {
    group: "group.customers",
    items: [
      { href: "/customers", label: "nav.customers", icon: "users", needs: "admin.order.view" },
      { href: "/wallet", label: "nav.wallet", icon: "wallet", needs: "admin.finance.manage" },
      { href: "/accounts", label: "nav.accounts", icon: "shield", needs: "admin.owner.manage" },
    ],
  },
  {
    group: "group.business",
    items: [
      { href: "/finance", label: "ops.finance", icon: "wallet", needs: "admin.finance.manage" },
      { href: "/finance/overview", label: "nav.financeOverview", icon: "chart", needs: "admin.finance.manage" },
      { href: "/analytics", label: "nav.analytics", icon: "chart", needs: "admin.report.view" },
      { href: "/pricing", label: "nav.pricing", icon: "tag", needs: "admin.pricing.manage" },
      { href: "/promotions", label: "src_layout.promotions", icon: "extras", needs: "admin.promotion.manage" },
      { href: "/vouchers", label: "nav.vouchers", icon: "tag", needs: "admin.growth.manage" },
      { href: "/ads", label: "nav.ads", icon: "trending", needs: "admin.ads.manage" },
      { href: "/growth", label: "ops.growth", icon: "trending", needs: "admin.growth.manage" },
      { href: "/plus", label: "nav.plus", icon: "extras", needs: "admin.growth.manage" },
      { href: "/points-rules", label: "nav.pointsRules", icon: "tag", needs: "admin.growth.manage" },
      { href: "/messages", label: "nav.messages", icon: "message", needs: "admin.broadcast.send" },
      { href: "/marketing", label: "nav.marketing", icon: "trending", needs: "admin.marketing.manage" },
    ],
  },
  {
    group: "group.platform",
    items: [
      { href: "/cities", label: "ops.cities", icon: "map", needs: "admin.city.manage" },
      { href: "/zones", label: "nav.zones", icon: "map", needs: "admin.city.manage" },
      { href: "/team", label: "nav.team", icon: "users", needs: "admin.administrator.manage" },
      { href: "/risk", label: "nav.risk", icon: "shield", needs: "admin.risk.manage" },
      { href: "/features", label: "nav.features", icon: "toggle", needs: "admin.feature.manage" },
      { href: "/app-settings", label: "nav.appSettings", icon: "settings", needs: "admin.feature.manage" },
      { href: "/status-page", label: "nav.statusPage", icon: "alert", needs: "admin.status_page.manage" },
      { href: "/push-health", label: "nav.pushHealth", icon: "bell", needs: "admin.feature.manage" },
      // Outside partner apps: API keys and webhooks (tracker G-126).
      { href: "/partners", label: "nav.partners", icon: "plug", needs: "admin.partner.manage" },
      { href: "/emails", label: "nav.emails", icon: "message", needs: ["admin.owner.manage", "admin.administrator.manage", "admin.audit.view"] },
      { href: "/network", label: "nav.network", icon: "globe", needs: "admin.network.manage" },
      { href: "/audit", label: "src_layout.audit", icon: "list", needs: "admin.audit.view" },
    ],
  },
];

/** The icon beside each folding section of the menu. */
const GROUP_ICON: Partial<Record<MessageKey, IconName>> = {
  "group.operations": "home",
  "group.logistics": "truck",
  "group.restaurants": "store",
  "group.customers": "users",
  "group.business": "wallet",
  "group.platform": "settings",
};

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
  const groups: ShellGroup[] = menuFor(NAV, user?.permissions ?? null).map((section) => ({
    label: section.group ? t(section.group) : null,
    icon: section.group ? GROUP_ICON[section.group] : undefined,
    items: section.items.map((item) => ({ href: item.href, label: t(item.label), icon: item.icon })),
  }));

  const notices: Notice[] = [];
  if (waitingRequests > 0) notices.push({ href: "/network", text: t("network.waitingNotice", { count: waitingRequests }), tone: "info" });
  if (user?.two_factor_grace_ends_at && !user.two_factor_enabled) {
    notices.push({
      href: "/security",
      text: t("security.graceReminder", { date: shortDate(user.two_factor_grace_ends_at, locale) }),
      tone: "warn",
    });
  }

  return (
    <AppShell
      brandName={t("src_layout.tastylife")}
      brandDetail={t("src_layout.admin")}
      groups={groups}
      topLeft={<PageSearch pages={groups.flatMap((g) => g.items.map((i) => ({ href: i.href, label: i.label })))} />}
      topRight={
        <>
          <LiveRefresh />
          <IdleSignOut />
          <NotificationMenu notices={notices} />
          <UserMenu
            name={user?.name ?? t("src_layout.admin")}
            detail={user?.role_label}
            links={[{ href: "/security", label: t("security.title"), icon: "shield" }]}
          >
            <ThemeSwitcher />
            <LanguageSwitcher />
            <SignOutButton />
          </UserMenu>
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
                <Link href="/security" className="font-medium underline">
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
