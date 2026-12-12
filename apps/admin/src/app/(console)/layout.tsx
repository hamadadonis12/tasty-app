import Link from "next/link";
import { redirect } from "next/navigation";

import { LanguageSwitcher } from "@/components/language-switcher";
import { IdleSignOut } from "@/components/idle-sign-out";
import { LiveRefresh } from "@/components/live-refresh";
import { SignOutButton } from "@/components/sign-out-button";
import { api, sessionToken } from "@/lib/api";
import { shortDate } from "@/lib/format";
import { currentUser, requireSession } from "@/lib/session";
import { getLocale, getT } from "@/lib/i18n/server";
import { signoutUrl } from "@/lib/signout-proof";

/** Each page and the permission it needs (audit AP-06). */
const NAV = [
  { href: "/", label: "src_layout.overview", needs: "admin.dashboard.view" },
  { href: "/deliveries", label: "src_layout.deliveries", needs: "admin.delivery.view" },
  { href: "/orders", label: "orders.title", needs: "admin.order.view" },
  // Support tools (tracker G-129, G-82, G-127/#51).
  { href: "/customers", label: "nav.customers", needs: "admin.order.view" },
  { href: "/analytics", label: "nav.analytics", needs: "admin.report.view" },
  { href: "/messages", label: "nav.messages", needs: "admin.broadcast.send" },
  { href: "/drivers", label: "src_layout.drivers", needs: "admin.driver.view" },
  { href: "/restaurants", label: "src_layout.restaurants", needs: "admin.restaurant.manage" },
  // Operations features (audits G-115, G-118, G-120, G-121, G-131).
  { href: "/applications", label: "nav.applications", needs: "admin.restaurant.manage" },
  { href: "/delivery-failures", label: "nav.failures", needs: "admin.delivery.view" },
  { href: "/drivers/documents", label: "nav.documents", needs: "admin.driver.view" },
  // The driver agreement and payout accounts (tracker G-121).
  { href: "/drivers/agreements", label: "nav.driverTerms", needs: "admin.driver.view" },
  { href: "/drivers/payout-accounts", label: "nav.payoutAccounts", needs: "admin.driver.view" },
  // Restaurant papers, contracts and payout accounts (close-out A5).
  { href: "/restaurant-kyc", label: "nav.restaurantKyc", needs: "admin.restaurant.status" },
  { href: "/pricing", label: "nav.pricing", needs: "admin.pricing.manage" },
  { href: "/risk", label: "nav.risk", needs: "admin.risk.manage" },
  { href: "/promotions", label: "src_layout.promotions", needs: "admin.promotion.manage" },
  { href: "/dispatch", label: "nav.dispatch", needs: "admin.dispatch.view" },
  { href: "/features", label: "nav.features", needs: "admin.feature.manage" },
  // What the apps read at start, and the public status page (enterprise gaps A8).
  { href: "/app-settings", label: "nav.appSettings", needs: "admin.feature.manage" },
  { href: "/status-page", label: "nav.statusPage", needs: "admin.feature.manage" },
  // Partner API keys and webhooks (tracker G-126).
  { href: "/partners", label: "nav.partners", needs: "admin.partner.manage" },
  // POS integrations (docs/integrations/pos-api.md).
  { href: "/integrations", label: "nav.integrations", needs: "admin.partner.manage" },
  { href: "/accounts", label: "nav.accounts", needs: "admin.owner.manage" },
  // Which addresses may open this console (docs/ops/admin-vpn.md).
  { href: "/network", label: "nav.network", needs: "admin.network.manage" },
  { href: "/cities", label: "ops.cities", needs: "admin.city.manage" },
  // Drawing delivery zones (enterprise gaps A4).
  { href: "/zones", label: "nav.zones", needs: "admin.city.manage" },
  { href: "/catalogue", label: "ops.catalogue", needs: "admin.catalogue.manage" },
  { href: "/finance", label: "ops.finance", needs: "admin.finance.manage" },
  { href: "/disputes", label: "ops.disputes", needs: "admin.dispute.manage" },
  { href: "/growth", label: "ops.growth", needs: "admin.growth.manage" },
  { href: "/support", label: "ops.support", needs: "admin.support.manage" },
  { href: "/audit", label: "src_layout.audit", needs: "admin.audit.view" },
] as const;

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

  return (
    <div className="min-h-screen">
      <header className="border-b border-black/10 bg-white">
        <div className="mx-auto flex max-w-6xl flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3">
          <Link href="/" className="text-base font-semibold">
            {t("src_layout.tastylife")} <span className="font-normal text-black/65">{t("src_layout.admin")}</span>
          </Link>

          <nav className="flex flex-wrap gap-x-4 gap-y-1 text-sm">
            {NAV.filter((item) => user === null || user.permissions.includes(item.needs)).map((item) => (
              <Link key={item.href} href={item.href} className="text-black/70 hover:text-black">
                {t(item.label)}
              </Link>
            ))}
          </nav>

          <LiveRefresh />
          <IdleSignOut />

          <div className="ml-auto flex items-center gap-3 text-sm">
            {user && (
              <span className="text-black/60">
                {user.name} · {user.role_label}
              </span>
            )}
            <Link href="/security" className="text-black/70 hover:text-black">
              {t("security.title")}
            </Link>
            <LanguageSwitcher />
            <SignOutButton />
          </div>
        </div>
      </header>

      {/* Two-step sign-in is required, and this account is in its grace
          period (audit G-69): a reminder with the date it ends. */}
      {user?.two_factor_grace_ends_at && !user.two_factor_enabled && (
        <div role="status" className="border-b border-amber-200 bg-amber-50 px-4 py-2 text-sm text-amber-900">
          <div className="mx-auto flex max-w-6xl flex-wrap items-center gap-x-3 gap-y-1">
            <span>{t("security.graceReminder", { date: shortDate(user.two_factor_grace_ends_at, await getLocale()) })}</span>
            <Link href="/security" className="font-medium underline">
              {t("security.turnOnNow")}
            </Link>
          </div>
        </div>
      )}

      {waitingRequests > 0 && (
        <div role="status" className="border-b border-sky-200 bg-sky-50 px-4 py-2 text-sm text-sky-900">
          <div className="mx-auto flex max-w-6xl flex-wrap items-center gap-x-3 gap-y-1">
            <span>{t("network.waitingNotice", { count: waitingRequests })}</span>
            <Link href="/network" className="font-medium underline">
              {t("network.decideNow")}
            </Link>
          </div>
        </div>
      )}

      <main className="mx-auto max-w-6xl space-y-5 px-4 py-6">{children}</main>
    </div>
  );
}
