import type { LiveDelivery, LiveDriver, LiveSnapshot } from "./types";

/** Which list a driver is in on the live page. */
export type LiveTab = "road" | "free" | "idle" | "off";

export function tabOf(driver: LiveDriver): LiveTab {
  switch (driver.status) {
    case "delivering":
      return "road";
    case "free":
      return "free";
    case "idle":
      return "idle";
    default:
      return "off";
  }
}

/** The colour a driver is drawn in: late tomato, delivering saffron, free mint, idle amber, else grey. */
export function colourOf(driver: LiveDriver, delivery: LiveDelivery | undefined): string {
  if (delivery?.late) return "#F2545B";
  switch (driver.status) {
    case "delivering":
      return "#FF9930";
    case "free":
      return "#4CC9A0";
    case "idle":
      return "#F5A524";
    default:
      return "#6F818D";
  }
}

export function deliveryOf(snapshot: LiveSnapshot, driver: LiveDriver): LiveDelivery | undefined {
  return driver.delivery_id === null ? undefined : snapshot.deliveries.find((d) => d.delivery_id === driver.delivery_id);
}

/** The drivers in a tab, the ones needing attention first: late, then most idle, then by name. */
export function driversIn(snapshot: LiveSnapshot, tab: LiveTab, search: string): LiveDriver[] {
  const term = search.trim().toLowerCase();

  return snapshot.drivers
    .filter((d) => tabOf(d) === tab)
    .filter((d) => {
      if (term === "") return true;
      const delivery = deliveryOf(snapshot, d);
      return (d.name ?? "").toLowerCase().includes(term) || (delivery?.order_reference ?? "").toLowerCase().includes(term);
    })
    .sort((a, b) => {
      const la = deliveryOf(snapshot, a)?.minutes_late ?? 0;
      const lb = deliveryOf(snapshot, b)?.minutes_late ?? 0;
      return lb - la || b.idle_minutes - a.idle_minutes || (a.name ?? "").localeCompare(b.name ?? "");
    });
}

/** The bearing in degrees from one point to another, for the arrow a moving driver is drawn as. */
export function bearing(from: { lat: number; lng: number }, to: { lat: number; lng: number }): number {
  const rad = Math.PI / 180;
  const y = Math.sin((to.lng - from.lng) * rad) * Math.cos(to.lat * rad);
  const x = Math.cos(from.lat * rad) * Math.sin(to.lat * rad) - Math.sin(from.lat * rad) * Math.cos(to.lat * rad) * Math.cos((to.lng - from.lng) * rad);
  return (Math.atan2(y, x) / rad + 360) % 360;
}

/** Where a delivering driver is heading next: the restaurant before pickup, the customer after. */
export function nextStop(delivery: LiveDelivery): { lat: number; lng: number } | null {
  const point = delivery.step <= 2 ? delivery.pickup : delivery.dropoff;
  const lat = point?.lat === null || point?.lat === undefined ? NaN : Number(point.lat);
  const lng = point?.lng === null || point?.lng === undefined ? NaN : Number(point.lng);
  return Number.isFinite(lat) && Number.isFinite(lng) ? { lat, lng } : null;
}
