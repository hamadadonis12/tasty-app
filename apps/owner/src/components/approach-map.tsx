"use client";

import { useEffect, useRef } from "react";
import type * as Leaflet from "leaflet";

type Point = { lat: number; lng: number };

/**
 * The driver on the way to the branch, on the order page's driver card. The
 * driver's point arrives rounded to about 100 metres and only until they
 * collect the food, so this shows roughly where they are, never exactly.
 */
export function ApproachMap({
  driver,
  branch,
  tileUrl,
  attribution,
  label,
}: {
  driver: Point | null;
  branch: Point;
  tileUrl: string;
  attribution: string;
  label: string;
}) {
  const holder = useRef<HTMLDivElement | null>(null);

  useEffect(() => {
    let cancelled = false;
    let map: Leaflet.Map | null = null;

    void Promise.all([import("leaflet"), import("leaflet/dist/leaflet.css")])
      .then(([module]) => {
        if (cancelled || holder.current === null) return;
        const L = (module as unknown as { default?: typeof Leaflet }).default ?? (module as unknown as typeof Leaflet);
        map = L.map(holder.current, { zoomControl: false, attributionControl: true, dragging: true, scrollWheelZoom: false });
        L.tileLayer(tileUrl, { maxZoom: 19, attribution }).addTo(map);

        const shop = L.circleMarker([branch.lat, branch.lng], { radius: 8, color: "#ffffff", weight: 3, fillColor: "#141414", fillOpacity: 1 }).addTo(map);
        if (driver) {
          const rider = L.circleMarker([driver.lat, driver.lng], { radius: 9, color: "#ffffff", weight: 3, fillColor: "#FF9930", fillOpacity: 1 }).addTo(map);
          L.polyline([[driver.lat, driver.lng], [branch.lat, branch.lng]], { color: "#FF9930", weight: 3, dashArray: "6 6", opacity: 0.9 }).addTo(map);
          map.fitBounds(L.latLngBounds([rider.getLatLng(), shop.getLatLng()]), { padding: [36, 36], maxZoom: 16 });
        } else {
          map.setView([branch.lat, branch.lng], 15);
        }
      })
      .catch(() => undefined);

    return () => {
      cancelled = true;
      map?.remove();
    };
  }, [driver, branch, tileUrl, attribution]);

  return <div ref={holder} role="img" aria-label={label} className="relative isolate z-0 h-44 w-full overflow-hidden rounded-2xl bg-snow/5" />;
}
