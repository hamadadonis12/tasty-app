"use client";

import { useRouter } from "next/navigation";
import { useEffect, useRef, useState } from "react";
import type * as Leaflet from "leaflet";

import { mapText } from "@/lib/map-text";

/**
 * The street map of the live operations page (admin design close-out):
 * Leaflet with OpenStreetMap tiles, like the zones page (ADMIN_MAP_TILE_URL
 * can point it elsewhere; Caddy's CSP allows the tile server).
 *
 * Drawn with plain circles and lines, so no marker pictures are downloaded:
 *  - a restaurant is a dark dot, the drop-off a white dot with a coloured
 *    ring, joined by a line (red when late, dashed while waiting for a
 *    driver);
 *  - a driver is a small dot: green when free, blue when carrying an order,
 *    grey when the last position is too old to trust.
 * Clicking an order's dot selects it on the page (the panel to give it to a
 * driver opens below the map). The map frames everything once when it
 * opens or the city changes; after that the live refreshes leave the view
 * where the person put it.
 */
export type MapOrder = {
  id: string;
  reference: string;
  restaurant: string;
  area: string;
  from: { lat: number; lng: number } | null;
  to: { lat: number; lng: number } | null;
  late: boolean;
  waiting: boolean;
  selected: boolean;
  href: string;
};

export type MapDriver = {
  id: string;
  name: string;
  at: { lat: number; lng: number };
  busy: boolean;
  fresh: boolean;
  label: string;
  /** Clicking the dot opens the driver's card (Call, Reassign). */
  href?: string;
  selected?: boolean;
};

/** Where orders came from lately: a soft circle per area, bigger with more orders. */
export type HeatPoint = { lat: number; lng: number; orders: number };

function colour(name: string, fallback: string): string {
  if (typeof window === "undefined") return fallback;
  const value = getComputedStyle(document.documentElement).getPropertyValue(name).trim();
  return value || fallback;
}

export function LiveMapView({
  tileUrl,
  attribution,
  centre,
  orders,
  drivers,
  fitKey,
  label,
  heat = [],
}: {
  tileUrl: string;
  attribution: string;
  centre: { lat: number; lng: number };
  orders: MapOrder[];
  drivers: MapDriver[];
  /** Changes when the city filter changes: the map frames everything again. */
  fitKey: string;
  label: string;
  heat?: HeatPoint[];
}) {
  const router = useRouter();
  const holder = useRef<HTMLDivElement | null>(null);
  const L = useRef<typeof Leaflet | null>(null);
  const map = useRef<Leaflet.Map | null>(null);
  const layer = useRef<Leaflet.LayerGroup | null>(null);
  const framed = useRef<string | null>(null);
  const [ready, setReady] = useState(false);

  useEffect(() => {
    let cancelled = false;

    // The stylesheet is loaded with the map, so pages and tests that never
    // draw it do not need it. Where Leaflet cannot run (tests), nothing is drawn.
    void Promise.all([import("leaflet"), import("leaflet/dist/leaflet.css")]).then(([module]) => {
      if (cancelled || holder.current === null || map.current !== null) return;
      const leaflet = (module as unknown as { default?: typeof Leaflet }).default ?? (module as unknown as typeof Leaflet);
      L.current = leaflet;
      const m = leaflet.map(holder.current, { zoomControl: true }).setView([centre.lat, centre.lng], 12);
      leaflet.tileLayer(tileUrl, { maxZoom: 19, attribution }).addTo(m);
      layer.current = leaflet.layerGroup().addTo(m);
      map.current = m;
      setReady(true);
    }).catch(() => undefined);

    return () => {
      cancelled = true;
      map.current?.remove();
      map.current = null;
      layer.current = null;
    };
    // Made once; the effect below redraws what is on it.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    const leaflet = L.current;
    const group = layer.current;
    const m = map.current;
    if (!ready || !leaflet || !group || !m) return;
    group.clearLayers();

    const ink = colour("--tl-text", "#101828");
    const surface = colour("--tl-surface", "#ffffff");
    const late = colour("--tl-danger", "#d92d20");
    const quiet = colour("--tl-text-subtle", "#667085");
    const free = colour("--tl-success", "#067647");
    const busy = colour("--tl-info", "#175cd3");
    const stale = colour("--tl-chart-compare", "#98a2b3");
    const points: [number, number][] = [];

    for (const o of orders) {
      if (o.from && o.to) {
        leaflet
          .polyline([[o.from.lat, o.from.lng], [o.to.lat, o.to.lng]], {
            color: o.late ? late : quiet,
            weight: o.late || o.selected ? 3 : 2,
            opacity: 0.8,
            dashArray: o.waiting ? "6 5" : undefined,
            interactive: false,
          })
          .addTo(group);
      }
      const open = () => router.push(o.href, { scroll: false });
      if (o.from) {
        points.push([o.from.lat, o.from.lng]);
        leaflet
          .circleMarker([o.from.lat, o.from.lng], { radius: 6, color: surface, weight: 2, fillColor: o.late ? late : ink, fillOpacity: 1 })
          .bindTooltip(mapText(`${o.restaurant} · ${o.reference}`))
          .on("click", open)
          .addTo(group);
      }
      if (o.to) {
        points.push([o.to.lat, o.to.lng]);
        leaflet
          .circleMarker([o.to.lat, o.to.lng], {
            radius: o.selected ? 10 : 7,
            color: o.late ? late : ink,
            weight: o.selected ? 4 : 3,
            fillColor: surface,
            fillOpacity: 1,
          })
          .bindTooltip(mapText(`${o.reference} · ${o.area}`))
          .on("click", open)
          .addTo(group);
      }
    }

    const hot = colour("--tl-brand", "#ff9930");
    const most = Math.max(1, ...heat.map((h) => h.orders));
    for (const h of heat) {
      points.push([h.lat, h.lng]);
      leaflet
        .circle([h.lat, h.lng], { radius: 250 + 650 * (h.orders / most), stroke: false, fillColor: hot, fillOpacity: 0.12 + 0.38 * (h.orders / most), interactive: false })
        .addTo(group);
    }

    for (const d of drivers) {
      points.push([d.at.lat, d.at.lng]);
      const dot = leaflet
        .circleMarker([d.at.lat, d.at.lng], {
          radius: d.selected ? 8 : 5,
          color: d.selected ? ink : surface,
          weight: d.selected ? 3 : 2,
          fillColor: !d.fresh ? stale : d.busy ? busy : free,
          fillOpacity: 1,
        })
        .bindTooltip(mapText(`${d.name} · ${d.label}`));
      if (d.href) {
        const href = d.href;
        dot.on("click", () => router.push(href, { scroll: false }));
      }
      dot.addTo(group);
    }

    if (framed.current !== fitKey && points.length > 0) {
      framed.current = fitKey;
      if (points.length === 1) m.setView(points[0], 14);
      else m.fitBounds(leaflet.latLngBounds(points), { padding: [32, 32], maxZoom: 15 });
    }
  }, [ready, orders, drivers, heat, fitKey, router]);

  return (
    <div
      ref={holder}
      role="region"
      aria-label={label}
      data-testid="live-map"
      className="relative z-0 h-[28rem] w-full overflow-hidden rounded-xl border border-line bg-muted lg:h-[34rem]"
    />
  );
}
