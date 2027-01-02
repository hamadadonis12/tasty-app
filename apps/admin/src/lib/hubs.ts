import type { IconName } from "@/components/icons";
import type { MessageKey } from "@/lib/i18n/translate";
import { activeHref } from "@/lib/active-nav";
import { allowed, type MenuNeeds } from "@/lib/menu";

/**
 * The admin menu as the portal redesign draws it (Dec 2026): five sections,
 * eleven entries. Each entry is a "hub" holding the pages that belong to it;
 * a hub with several pages shows them as tabs under the top bar. Every page
 * that was in the old menu is still reachable from its hub.
 */
export type HubPage = { href: string; label: MessageKey; needs: MenuNeeds };
export type Hub = { key: string; label: MessageKey; icon: IconName; pages: HubPage[]; tone?: "count" | "quiet" | "alert" };
export type HubSection = { label: MessageKey; hubs: Hub[] };

export const HUBS: HubSection[] = [
  {
    label: "group.operations",
    hubs: [
      { key: "overview", label: "src_layout.overview", icon: "home", pages: [{ href: "/", label: "src_layout.overview", needs: "admin.dashboard.view" }] },
      { key: "orders", label: "orders.title", icon: "orders", tone: "count", pages: [{ href: "/orders", label: "orders.title", needs: "admin.order.view" }] },
      { key: "refunds", label: "nav.refunds", icon: "refund", tone: "count", pages: [{ href: "/refunds", label: "nav.refunds", needs: "admin.finance.manage" }] },
      {
        key: "support",
        label: "hub.support",
        icon: "chat",
        tone: "quiet",
        pages: [
          { href: "/support/chats", label: "inbox.tab", needs: "admin.support.manage" },
          { href: "/support", label: "ops.support", needs: "admin.support.manage" },
          { href: "/disputes", label: "ops.disputes", needs: "admin.dispute.manage" },
        ],
      },
    ],
  },
  {
    label: "group.logistics",
    hubs: [
      {
        key: "logistics",
        label: "hub.liveMap",
        icon: "pin",
        tone: "alert",
        pages: [
          { href: "/live-map", label: "nav.liveMap", needs: "admin.delivery.view" },
          { href: "/dispatch", label: "nav.dispatch", needs: "admin.dispatch.view" },
          { href: "/deliveries", label: "src_layout.deliveries", needs: "admin.delivery.view" },
          { href: "/delivery-failures", label: "nav.failures", needs: "admin.delivery.view" },
          { href: "/pricing", label: "nav.zonesSurge", needs: "admin.pricing.manage" },
        ],
      },
      {
        key: "drivers",
        label: "hub.drivers",
        icon: "bike",
        pages: [
          { href: "/drivers", label: "src_layout.drivers", needs: "admin.driver.view" },
          { href: "/fleets", label: "nav.fleets", needs: "admin.fleet.manage" },
          { href: "/drivers/documents", label: "nav.documents", needs: "admin.driver.view" },
          { href: "/drivers/agreements", label: "nav.driverTerms", needs: "admin.driver.view" },
          { href: "/drivers/payout-accounts", label: "nav.payoutAccounts", needs: "admin.driver.view" },
        ],
      },
    ],
  },
  {
    label: "hub.partnersGroup",
    hubs: [
      {
        key: "restaurants",
        label: "src_layout.restaurants",
        icon: "store",
        tone: "quiet",
        pages: [
          { href: "/restaurants", label: "src_layout.restaurants", needs: "admin.restaurant.manage" },
          { href: "/applications", label: "nav.applications", needs: "admin.restaurant.manage" },
          { href: "/restaurant-kyc", label: "nav.restaurantKyc", needs: "admin.restaurant.status" },
          { href: "/catalogue", label: "ops.catalogue", needs: "admin.catalogue.manage" },
          { href: "/offers", label: "nav.restaurantOffers", needs: "admin.promotion.manage" },
          { href: "/reviews", label: "nav.reportedReviews", needs: "admin.catalogue.manage" },
          { href: "/integrations", label: "nav.integrations", needs: "admin.partner.manage" },
        ],
      },
      {
        key: "customers",
        label: "nav.customers",
        icon: "users",
        pages: [
          { href: "/customers", label: "nav.customers", needs: "admin.order.view" },
          { href: "/wallet", label: "nav.wallet", needs: "admin.finance.manage" },
          { href: "/accounts", label: "nav.accounts", needs: "admin.owner.manage" },
        ],
      },
    ],
  },
  {
    label: "group.business",
    hubs: [
      {
        key: "finance",
        label: "hub.finance",
        icon: "card",
        pages: [
          { href: "/finance/payouts", label: "nav.financeBoard", needs: "admin.finance.manage" },
          { href: "/finance", label: "ops.finance", needs: "admin.finance.manage" },
          { href: "/analytics", label: "nav.analytics", needs: "admin.report.view" },
        ],
      },
      {
        key: "growth",
        label: "hub.growth",
        icon: "trending",
        pages: [
          { href: "/growth/summary", label: "nav.growthBoard", needs: "admin.growth.manage" },
          { href: "/growth", label: "ops.growth", needs: "admin.growth.manage" },
          // Money off first (offers, codes, points, Plus), then reaching customers (banners, messages, campaigns).
          { href: "/promotions", label: "src_layout.promotions", needs: "admin.promotion.manage" },
          { href: "/vouchers", label: "nav.vouchers", needs: "admin.growth.manage" },
          { href: "/points-rules", label: "nav.pointsRules", needs: "admin.growth.manage" },
          { href: "/plus", label: "nav.plus", needs: "admin.growth.manage" },
          { href: "/ads", label: "nav.ads", needs: "admin.ads.manage" },
          { href: "/messages", label: "nav.messages", needs: "admin.broadcast.send" },
          { href: "/marketing", label: "nav.marketing", needs: "admin.marketing.manage" },
        ],
      },
    ],
  },
  {
    label: "group.platform",
    hubs: [
      {
        key: "platform",
        label: "hub.platform",
        icon: "settings",
        pages: [
          { href: "/platform", label: "nav.platformBoard", needs: ["admin.city.manage", "admin.feature.manage", "admin.administrator.manage", "admin.audit.view"] },
          { href: "/cities", label: "ops.cities", needs: "admin.city.manage" },
          { href: "/zones", label: "nav.zones", needs: "admin.city.manage" },
          { href: "/team", label: "nav.team", needs: "admin.administrator.manage" },
          { href: "/risk", label: "nav.risk", needs: "admin.risk.manage" },
          { href: "/features", label: "nav.features", needs: "admin.feature.manage" },
          { href: "/app-settings", label: "nav.appSettings", needs: "admin.feature.manage" },
          { href: "/status-page", label: "nav.statusPage", needs: "admin.status_page.manage" },
          { href: "/push-health", label: "nav.pushHealth", needs: "admin.feature.manage" },
          { href: "/partners", label: "nav.partners", needs: "admin.partner.manage" },
          { href: "/emails", label: "nav.emails", needs: ["admin.owner.manage", "admin.administrator.manage", "admin.audit.view"] },
          { href: "/network", label: "nav.network", needs: "admin.network.manage" },
          { href: "/audit", label: "src_layout.audit", needs: "admin.audit.view" },
        ],
      },
    ],
  },
];

/**
 * Only the pages this account may open, and only the hubs and sections with
 * at least one of them. No permissions known: nothing (staging report,
 * finding 3).
 */
export function hubsFor(permissions: readonly string[] | null, sections: readonly HubSection[] = HUBS): HubSection[] {
  return sections
    .map((section) => ({
      ...section,
      hubs: section.hubs
        .map((hub) => ({ ...hub, pages: hub.pages.filter((page) => allowed(page.needs, permissions)) }))
        .filter((hub) => hub.pages.length > 0),
    }))
    .filter((section) => section.hubs.length > 0);
}

/** The hub and page on screen: the longest page address that matches. */
export function placeOf<S extends { label: string; hubs: { pages: { href: string }[] }[] }>(
  pathname: string,
  sections: readonly S[],
): { section: S; hub: S["hubs"][number]; href: string } | null {
  const href = activeHref(pathname, sections.flatMap((s) => s.hubs.flatMap((h) => h.pages.map((p) => p.href))));
  if (href === null) return null;
  for (const section of sections) {
    for (const hub of section.hubs) {
      if (hub.pages.some((p) => p.href === href)) return { section, hub, href };
    }
  }
  return null;
}
