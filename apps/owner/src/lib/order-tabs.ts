/**
 * The order list's tabs and the API filter each one asks for.
 *
 * "live" is what the kitchen works on now; "scheduled" is orders for later
 * not yet sent to the kitchen (tracker G-124), which the API keeps out of
 * "live" and lists soonest first.
 */
export const ORDER_TABS = ["live", "scheduled", "delivered", "cancelled"] as const;

export type OrderTab = (typeof ORDER_TABS)[number];

export function orderFilter(tab: string): string {
  if (tab === "live") return "live=1";
  if (tab === "scheduled") return "scheduled=1";
  return `status=${encodeURIComponent(tab)}`;
}
