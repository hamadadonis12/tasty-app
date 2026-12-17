"use client";

import { useEffect, useRef, useState } from "react";
import type * as Leaflet from "leaflet";

import { DEFAULT_CENTRE, DEFAULT_TILE_URL } from "@/lib/map-tiles";
import { bearing, colourOf, deliveryOf, nextStop } from "@/lib/live";
import { initials } from "@/lib/format";
import type { LiveSnapshot } from "@/lib/types";

type Props = {
  snapshot: LiveSnapshot;
  selectedDriverId: string | null;
  onSelect: (driverId: string) => void;
  tileUrl: string;
  attribution: string;
  /** Room the floating panels take, so the map fits drivers into the visible middle. */
  padding: { left: number; right: number; top: number; bottom: number };
};

const ARROW = (deg: number) =>
  `<svg width="15" height="15" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l7 18-7-4-7 4z" fill="#0B151C" transform="rotate(${deg.toFixed(0)} 12 12)"/></svg>`;

const PIN =
  '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="M4 11h16M5 15h14a3 3 0 0 1-3 4H8a3 3 0 0 1-3-4zM6 11a6 6 0 0 1 12 0"/></svg>';

function escape(text: string): string {
  return text.replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[c] ?? c);
}

/**
 * The live map: the fleet's drivers where they are, the selected driver's
 * trip (restaurant pin, the route as a glowing line, the drop-off ring and
 * the minutes left), and the other trips as thin lines in their colour.
 * Lines are straight between the stops: the portal shows where people are
 * going, not a turn-by-turn route.
 *
 * Leaflet is loaded in the browser only; markers are redrawn on each update,
 * and the view fits the drivers once, then stays where the dispatcher put it.
 */
/**
 * The map pictures follow light and dark. OpenStreetMap, the default, has no
 * dark set, so in dark mode its pictures are dimmed with a filter
 * (globals.css, `[data-tiles="dim"]`). A CARTO address set with
 * FLEET_MAP_TILE_URL switches to its light twin ("positron") unless the page
 * is dark; any other provider is used as given.
 */
function useThemedTiles(tileUrl: string): { url: string; dim: boolean } {
  const [dark, setDark] = useState(false);
  useEffect(() => {
    const read = () => setDark(document.documentElement.getAttribute("data-theme") === "dark");
    read();
    const watch = new MutationObserver(read);
    watch.observe(document.documentElement, { attributes: true, attributeFilter: ["data-theme"] });
    return () => watch.disconnect();
  }, []);
  return {
    url: dark ? tileUrl : tileUrl.replace("/dark_all/", "/light_all/"),
    dim: dark && tileUrl === DEFAULT_TILE_URL,
  };
}

export function LiveMap(props: Props) {
  const { onSelect, attribution } = props;
  const { url: tileUrl, dim } = useThemedTiles(props.tileUrl);
  const box = useRef<HTMLDivElement>(null);
  const map = useRef<Leaflet.Map | null>(null);
  const layer = useRef<Leaflet.LayerGroup | null>(null);
  const leaflet = useRef<typeof Leaflet | null>(null);
  const fitted = useRef(false);
  const select = useRef(onSelect);
  const latest = useRef(props);

  useEffect(() => {
    select.current = onSelect;
  }, [onSelect]);

  useEffect(() => {
    let cancelled = false;

    void import("leaflet").then((L) => {
      if (cancelled || box.current === null || map.current !== null) return;
      leaflet.current = L;
      map.current = L.map(box.current, { zoomControl: false, attributionControl: true }).setView(DEFAULT_CENTRE, 13);
      L.control.zoom({ position: "bottomright" }).addTo(map.current);
      // OpenStreetMap's volunteer servers: no doubled-up retina requests (its usage policy).
      L.tileLayer(tileUrl, { attribution, maxZoom: 19, subdomains: "abcd", detectRetina: tileUrl !== DEFAULT_TILE_URL }).addTo(map.current);
      layer.current = L.layerGroup().addTo(map.current);
      draw(L, map.current, layer.current, latest.current, fitted, (id) => select.current(id));
    });

    return () => {
      cancelled = true;
      map.current?.remove();
      map.current = null;
    };
    // The map is made once; updates go through draw() below.
  }, [tileUrl, attribution]);

  useEffect(() => {
    latest.current = props;
    if (leaflet.current && map.current && layer.current) {
      draw(leaflet.current, map.current, layer.current, props, fitted, (id) => select.current(id));
    }
  });

  return <div ref={box} className="absolute inset-0" role="application" aria-label="Live map" data-tiles={dim ? "dim" : undefined} />;
}

/** Redraws every marker and line from the latest snapshot. */
function draw(L: typeof Leaflet, map: Leaflet.Map, group: Leaflet.LayerGroup, props: Props, fitted: { current: boolean }, select: (id: string) => void): void {
  const { snapshot, selectedDriverId, padding } = props;

  group.clearLayers();
  const points: Leaflet.LatLngExpression[] = [];

  for (const driver of snapshot.drivers) {
    if (driver.location === null) continue;
    const here = { lat: driver.location.lat, lng: driver.location.lng };
    const delivery = deliveryOf(snapshot, driver);
    const colour = colourOf(driver, delivery);
    const selected = driver.driver_id === selectedDriverId;
    const stop = delivery ? nextStop(delivery) : null;
    points.push([here.lat, here.lng]);

    if (delivery) {
      const route: Leaflet.LatLngExpression[] = [[here.lat, here.lng]];
      const pickup = delivery.pickup && delivery.pickup.lat !== null ? [Number(delivery.pickup.lat), Number(delivery.pickup.lng)] : null;
      const drop = delivery.dropoff.lat !== null && delivery.dropoff.lng !== null ? [delivery.dropoff.lat, delivery.dropoff.lng] : null;
      if (delivery.step <= 2 && pickup) route.push(pickup as [number, number]);
      if (drop) route.push(drop as [number, number]);
      // The whole trip is in view on first load, not just the driver.
      points.push(...route.slice(1));

      if (selected) {
        L.polyline(route, { color: "#FF9930", weight: 9, opacity: 0.25, interactive: false }).addTo(group);
        L.polyline(route, { color: "#FF9930", weight: 3.5, opacity: 1, interactive: false }).addTo(group);
        if (pickup && delivery.step <= 2) {
          L.marker(pickup as [number, number], {
            icon: L.divIcon({
              className: "",
              html: `<div class="marker-pin" title="${escape(delivery.restaurant ?? "")}">${PIN}</div>`,
              iconSize: [24, 24],
              iconAnchor: [12, 12],
            }),
            interactive: false,
          }).addTo(group);
        }
        if (drop) {
          L.marker(drop as [number, number], {
            icon: L.divIcon({ className: "", html: '<div class="marker-drop"></div>', iconSize: [18, 18], iconAnchor: [9, 9] }),
            interactive: false,
          }).addTo(group);
        }
      } else {
        L.polyline(route, { color: colour, weight: 2.5, opacity: 0.75, interactive: false }).addTo(group);
      }
    }

    const size = selected ? 36 : 30;
    const arrow = stop ? ARROW(bearing(here, stop)) : "";
    const inner = arrow || `<span style="font:600 11px var(--ui);color:#0B151C">${escape(initials(driver.name))}</span>`;
    const pulse = delivery?.late ? " pulse" : "";
    const stale = driver.location.is_fresh ? "" : " marker-stale";

    const marker = L.marker([here.lat, here.lng], {
      icon: L.divIcon({
        className: "",
        html: `<div class="marker-driver${selected ? " is-selected" : ""}${pulse}${stale}" style="width:${size}px;height:${size}px;background:${colour}" title="${escape(driver.name ?? "")}">${inner}</div>`,
        iconSize: [size, size],
        iconAnchor: [size / 2, size / 2],
      }),
      keyboard: true,
      title: driver.name ?? "",
      zIndexOffset: selected ? 1000 : delivery ? 500 : 0,
    }).addTo(group);
    marker.on("click", () => select(driver.driver_id));

    if (selected && delivery?.eta_minutes !== null && delivery?.eta_minutes !== undefined) {
      L.marker([here.lat, here.lng], {
        icon: L.divIcon({
          className: "",
          html: `<div class="marker-eta num">${delivery.late ? "+" + delivery.minutes_late : delivery.eta_minutes} min</div>`,
          iconSize: [60, 22],
          iconAnchor: [-24, 24],
        }),
        interactive: false,
        zIndexOffset: 1100,
      }).addTo(group);
    }
  }

  if (!fitted.current && points.length > 0) {
    fitted.current = true;
    map.fitBounds(L.latLngBounds(points), {
      paddingTopLeft: [padding.left, padding.top],
      paddingBottomRight: [padding.right, padding.bottom],
      maxZoom: 15,
    });
  }
}
