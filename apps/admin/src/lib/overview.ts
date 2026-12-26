import type { PosConnection } from "./integration-types";

/**
 * The overview page's operations home (admin design close-out): the
 * figures beside last week, and the list of problems waiting for a person.
 * Kept apart from the page so the rules can be tested on their own.
 */

/** GET /admin/dashboard/summary, as DashboardSummaryController sends it. */
export type DaySummary = {
  orders: number;
  gmv_minor: number;
  delivered: number;
  cancelled: number;
  average_delivery_minutes: number | null;
};

/** One hour of the day; sales, cancellations and delivery time absent from older APIs. */
export type HourFigures = { hour: number; orders: number; gmv_minor?: number; cancelled?: number; delivery_minutes?: number | null };

export type DashboardSummary = {
  generated_at: string;
  currency: string;
  timezone: string;
  city_name?: string | null;
  today: DaySummary;
  same_day_last_week: DaySummary;
  live: {
    active_orders: number;
    late_orders: number;
    waiting_for_driver: number;
    online_drivers: number;
    free_drivers: number;
    /** Handed to operations by the system (report R1, P3, bug 6); absent from older APIs. */
    escalated?: number;
  };
  /** The ones waiting longest, a few by name. */
  escalated?: { delivery_id: string; order_reference: string | null; restaurant: string | null; reason: string | null; escalated_at: string | null }[];
  /** Which day the figures are for (the overview's day picker); absent from older APIs. */
  day?: "today" | "yesterday";
  by_hour: { today: HourFigures[]; same_day_last_week: HourFigures[] };
  zones?: { zone: string; live: number; delivery_minutes: number | null; on_time_percent: number | null }[];
  top_restaurants?: { name: string; zone: string | null; orders: number; gmv_minor: number }[];
  refunds_waiting?: { count: number; amount_minor: number; oldest_minutes: number | null };
  restaurants_open?: number;
  support: { open_cases: number; waiting_chats: number };
  late_orders: { delivery_id: string; order_reference: string | null; restaurant: string | null; late_reason: string | null; minutes_late: number }[];
  queues: {
    drivers_kyc: number;
    restaurant_documents: number;
    driver_payout_accounts: number;
    restaurant_payout_accounts: number;
    offers_to_review: number;
    reported_reviews: number;
    network_requests: number;
    drivers_over_cash_limit?: number;
    /** Live restaurants with no commission rule in force: they earn TastyLife nothing (QA S2). */
    restaurants_without_commission?: number;
  };
};

export type Delta = { percent: number | null; direction: "up" | "down" | "flat"; good: boolean | null };

/**
 * Today against last week. `higherIsBetter` decides the colour: more orders
 * is good, more cancellations is bad. With nothing last week there is no
 * percentage to give (it would be "infinitely more"), only the direction.
 */
export function compare(now: number | null, before: number | null, higherIsBetter: boolean): Delta | null {
  if (now === null || before === null) return null;
  if (now === before) return { percent: 0, direction: "flat", good: null };
  const direction = now > before ? "up" : "down";
  return {
    percent: before === 0 ? null : Math.round(((now - before) / before) * 100),
    direction,
    good: direction === "up" ? higherIsBetter : !higherIsBetter,
  };
}

/** A POS connection whose orders are not reaching the till. */
export function posFailing(connection: PosConnection): boolean {
  return (
    connection.environment === "production" &&
    connection.status === "active" &&
    (connection.health.dead > 0 || connection.health.address_switched_off)
  );
}

export type Problem = {
  id: string;
  count: number;
  href: string;
  /** The permission the page behind it needs; the item is hidden without it. */
  needs: string | string[];
  tone: "bad" | "warn" | "info";
};

/** The old dashboard's "Needs a person" counts (GET /admin/dashboard). */
export type Attention = {
  failed_deliveries: number;
  risk_flags: number;
  orders_on_hold: number;
  restaurant_applications: number;
  restaurants_ready_to_open: number;
  documents_expiring: number;
};

/**
 * Everything waiting for a person, worst first, each linking to the page
 * where it is dealt with. Only items the person may open are kept. Items at
 * zero are kept too (the page shows them as "all clear" below the others),
 * so the list does not change shape and the person can see what was checked.
 *
 * Drivers over their cash limit are not listed: TastyLife has no cash limit
 * for drivers yet (there is no such field), only the cash each one holds.
 */
export function problems(
  summary: DashboardSummary,
  attention: Attention | null,
  stuckDeliveries: number,
  posConnections: PosConnection[] | null,
  permissions: string[] | null,
): Problem[] {
  const q = summary.queues;
  const list: Problem[] = [
    { id: "escalated", count: summary.live.escalated ?? 0, href: "/deliveries?needs_help=1", needs: "admin.delivery.view", tone: "bad" },
    { id: "late", count: summary.live.late_orders, href: "/live-map?late=1", needs: "admin.delivery.view", tone: "bad" },
    { id: "unassigned", count: summary.live.waiting_for_driver, href: "/live-map?stage=waiting", needs: "admin.delivery.view", tone: "bad" },
    { id: "stuck", count: stuckDeliveries, href: "/deliveries?stuck=1", needs: "admin.delivery.view", tone: "bad" },
    ...(posConnections === null
      ? []
      : [{ id: "pos", count: posConnections.filter(posFailing).length, href: "/integrations", needs: "admin.partner.manage", tone: "bad" as const }]),
    { id: "failed", count: attention?.failed_deliveries ?? 0, href: "/delivery-failures", needs: "admin.delivery.view", tone: "warn" },
    {
      id: "noCommission",
      count: q.restaurants_without_commission ?? 0,
      href: "/finance#commission",
      needs: "admin.finance.manage",
      tone: "bad",
    },
    { id: "cashLimit", count: q.drivers_over_cash_limit ?? 0, href: "/finance", needs: "admin.finance.manage", tone: "warn" },
    { id: "chats", count: summary.support.waiting_chats, href: "/support/chats", needs: "admin.support.manage", tone: "warn" },
    { id: "held", count: attention?.orders_on_hold ?? 0, href: "/risk", needs: "admin.risk.manage", tone: "warn" },
    { id: "flags", count: attention?.risk_flags ?? 0, href: "/risk", needs: "admin.risk.manage", tone: "warn" },
    { id: "driverKyc", count: q.drivers_kyc, href: "/drivers?kyc_status=pending", needs: "admin.driver.view", tone: "info" },
    { id: "restaurantPapers", count: q.restaurant_documents, href: "/restaurant-kyc", needs: "admin.restaurant.status", tone: "info" },
    { id: "driverPayouts", count: q.driver_payout_accounts, href: "/drivers/payout-accounts", needs: "admin.driver.view", tone: "info" },
    {
      id: "restaurantPayouts",
      count: q.restaurant_payout_accounts,
      href: "/restaurant-kyc/payout-accounts",
      needs: ["admin.restaurant.status", "admin.finance.manage"],
      tone: "info",
    },
    { id: "offers", count: q.offers_to_review, href: "/offers", needs: "admin.promotion.manage", tone: "info" },
    { id: "reviews", count: q.reported_reviews, href: "/reviews", needs: "admin.catalogue.manage", tone: "info" },
    { id: "network", count: q.network_requests, href: "/network", needs: "admin.network.manage", tone: "info" },
    { id: "applications", count: attention?.restaurant_applications ?? 0, href: "/applications", needs: "admin.restaurant.manage", tone: "info" },
    { id: "readyToOpen", count: attention?.restaurants_ready_to_open ?? 0, href: "/restaurants?status=pending", needs: "admin.restaurant.manage", tone: "info" },
    { id: "documents", count: attention?.documents_expiring ?? 0, href: "/drivers/documents?days=14", needs: "admin.driver.view", tone: "info" },
  ];

  const allowed = (needs: string | string[]) =>
    permissions === null || (Array.isArray(needs) ? needs : [needs]).some((n) => permissions.includes(n));
  const rank = { bad: 0, warn: 1, info: 2 } as const;

  return list
    .filter((p) => allowed(p.needs))
    .sort((a, b) => Number(b.count > 0) - Number(a.count > 0) || rank[a.tone] - rank[b.tone]);
}

/** The tag beside each item in "Needs you now", by what kind of problem it is. */
export const PROBLEM_TAG: Record<string, { key: string; tone: "red" | "orange" | "blue" }> = {
  escalated: { key: "needs.tagStuck", tone: "red" },
  late: { key: "needs.tagLate", tone: "red" },
  unassigned: { key: "needs.tagNoDriver", tone: "red" },
  stuck: { key: "needs.tagStuck", tone: "red" },
  pos: { key: "needs.tagTill", tone: "red" },
  failed: { key: "needs.tagDelivery", tone: "orange" },
  noCommission: { key: "needs.tagRestaurant", tone: "orange" },
  cashLimit: { key: "needs.tagCash", tone: "orange" },
  chats: { key: "needs.tagSupport", tone: "orange" },
  held: { key: "needs.tagRisk", tone: "orange" },
  flags: { key: "needs.tagRisk", tone: "orange" },
  driverKyc: { key: "needs.tagDrivers", tone: "blue" },
  driverPayouts: { key: "needs.tagDrivers", tone: "blue" },
  documents: { key: "needs.tagDrivers", tone: "blue" },
  restaurantPapers: { key: "needs.tagRestaurant", tone: "blue" },
  restaurantPayouts: { key: "needs.tagRestaurant", tone: "blue" },
  applications: { key: "needs.tagRestaurant", tone: "blue" },
  readyToOpen: { key: "needs.tagRestaurant", tone: "blue" },
  offers: { key: "needs.tagOffers", tone: "blue" },
  reviews: { key: "needs.tagReviews", tone: "blue" },
  network: { key: "needs.tagAccess", tone: "blue" },
};

/** Running totals through the day, for the small lines on the figure cards. */
export function runningTotal(values: number[]): number[] {
  let sum = 0;
  return values.map((v) => (sum += v));
}

/** "Good morning" until noon, "good afternoon" until six, then "good evening", on the city's clock. */
export function partOfDay(hour: number): "morning" | "afternoon" | "evening" {
  return hour < 12 ? "morning" : hour < 18 ? "afternoon" : "evening";
}
