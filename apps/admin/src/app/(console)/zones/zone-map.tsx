"use client";

import "leaflet/dist/leaflet.css";

import { useEffect, useRef, useState } from "react";
import type * as Leaflet from "leaflet";

import { mapText } from "@/lib/map-text";
import { fromGeoJson, midpoints, type LatLng, type PolygonGeometry } from "@/lib/zones-geo";

/**
 * The map of the zone drawing tool (enterprise gaps A4): Leaflet with
 * OpenStreetMap tiles (or the tile server set in ADMIN_MAP_TILE_URL). No
 * Google key exists for the console, and Leaflet needs none.
 *
 * What a person can do, by mode:
 *  - draw: each click on the map adds a corner at the end of the outline;
 *  - edit: drag a corner to move it, click a small middle dot to add a
 *    corner there, double-click a corner to remove it;
 *  - test: each click drops a test point (the preview then says whether it
 *    would be served);
 *  - view: look only.
 * Other zones of the city are drawn in grey, branches as small squares and
 * saved addresses from the preview as dots (rounded to about 100 m).
 */
export type ZoneMapMode = "draw" | "edit" | "test" | "view";

export type ZoneMapProps = {
  tileUrl: string;
  attribution: string;
  centre: { lat: number; lng: number };
  outline: LatLng[];
  holes: LatLng[][];
  mode: ZoneMapMode;
  onOutlineChange: (outline: LatLng[]) => void;
  onTestPoint: (point: LatLng) => void;
  others: { name: string; geometry: PolygonGeometry; active: boolean }[];
  branches: { name: string; lat: number; lng: number; inZone: boolean }[];
  samples: { lat: number; lng: number }[];
  testPoints: { lat: number; lng: number; inside: boolean | null }[];
  /** Changing this number re-centres the map on the outline. */
  fitKey: number;
  labels: { removeCorner: string; addCorner: string };
};

export function ZoneMap(props: ZoneMapProps) {
  const { outline, holes, mode, labels, others, samples, branches, testPoints, fitKey } = props;
  const holder = useRef<HTMLDivElement | null>(null);
  const L = useRef<typeof Leaflet | null>(null);
  const map = useRef<Leaflet.Map | null>(null);
  const layers = useRef<{
    others: Leaflet.LayerGroup;
    shape: Leaflet.LayerGroup;
    handles: Leaflet.LayerGroup;
    markers: Leaflet.LayerGroup;
  } | null>(null);
  // The latest props, for Leaflet's event handlers set up once.
  const latest = useRef(props);
  useEffect(() => {
    latest.current = props;
  });
  const [ready, setReady] = useState(false);

  // Create the map once.
  useEffect(() => {
    let cancelled = false;

    void import("leaflet").then((module) => {
      if (cancelled || holder.current === null || map.current !== null) return;
      const leaflet = (module as unknown as { default?: typeof Leaflet }).default ?? (module as unknown as typeof Leaflet);
      L.current = leaflet;

      const m = leaflet.map(holder.current, { doubleClickZoom: false }).setView([props.centre.lat, props.centre.lng], 12);
      leaflet.tileLayer(props.tileUrl, { maxZoom: 19, attribution: props.attribution }).addTo(m);

      layers.current = {
        others: leaflet.layerGroup().addTo(m),
        shape: leaflet.layerGroup().addTo(m),
        markers: leaflet.layerGroup().addTo(m),
        handles: leaflet.layerGroup().addTo(m),
      };

      m.on("click", (event: Leaflet.LeafletMouseEvent) => {
        const current = latest.current;
        const point: LatLng = [event.latlng.lat, event.latlng.lng];
        if (current.mode === "draw") current.onOutlineChange([...current.outline, point]);
        if (current.mode === "test") current.onTestPoint(point);
      });

      map.current = m;
      setReady(true);
    });

    return () => {
      cancelled = true;
      map.current?.remove();
      map.current = null;
      layers.current = null;
    };
    // The map is made once; later changes go through the effects below.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  // Other zones, in grey.
  useEffect(() => {
    const leaflet = L.current;
    const group = layers.current?.others;
    if (!ready || !leaflet || !group) return;
    group.clearLayers();
    for (const zone of others) {
      const { outline, holes } = fromGeoJson(zone.geometry);
      leaflet
        .polygon([outline, ...holes], { color: zone.active ? "#6b7280" : "#c4c4c4", weight: 1, fillOpacity: 0.08, dashArray: zone.active ? undefined : "4 4", interactive: false })
        .bindTooltip(mapText(zone.name))
        .addTo(group);
    }
  }, [ready, others]);

  // The shape being drawn, its corners and the "add a corner" dots.
  useEffect(() => {
    const leaflet = L.current;
    const shape = layers.current?.shape;
    const handles = layers.current?.handles;
    if (!ready || !leaflet || !shape || !handles) return;
    shape.clearLayers();
    handles.clearLayers();

    if (outline.length >= 3) {
      leaflet.polygon([outline, ...holes], { color: "#d97706", weight: 2, fillOpacity: 0.18 }).addTo(shape);
    } else if (outline.length === 2) {
      leaflet.polyline(outline, { color: "#d97706", weight: 2 }).addTo(shape);
    }

    if (mode !== "draw" && mode !== "edit") return;

    outline.forEach((point, index) => {
      const corner = leaflet
        .marker(point, {
          draggable: mode === "edit",
          title: labels.removeCorner,
          keyboard: false,
          icon: leaflet.divIcon({ className: "", html: '<span style="display:block;width:14px;height:14px;border-radius:7px;background:#fff;border:3px solid #d97706"></span>', iconSize: [14, 14], iconAnchor: [7, 7] }),
        })
        .addTo(handles);

      corner.on("dragend", () => {
        const at = corner.getLatLng();
        const next = [...latest.current.outline];
        next[index] = [at.lat, at.lng];
        latest.current.onOutlineChange(next);
      });
      corner.on("dblclick", () => {
        latest.current.onOutlineChange(latest.current.outline.filter((_, i) => i !== index));
      });
    });

    if (mode === "edit" && outline.length >= 3) {
      for (const { after, at } of midpoints(outline)) {
        leaflet
          .marker(at, {
            title: labels.addCorner,
            keyboard: false,
            icon: leaflet.divIcon({ className: "", html: '<span style="display:block;width:10px;height:10px;border-radius:5px;background:#d97706;opacity:.55"></span>', iconSize: [10, 10], iconAnchor: [5, 5] }),
          })
          .on("click", () => {
            const next = [...latest.current.outline];
            next.splice(after + 1, 0, at);
            latest.current.onOutlineChange(next);
          })
          .addTo(handles);
      }
    }
  }, [ready, outline, holes, mode, labels]);

  // Branches, address dots and test points.
  useEffect(() => {
    const leaflet = L.current;
    const group = layers.current?.markers;
    if (!ready || !leaflet || !group) return;
    group.clearLayers();

    for (const sample of samples) {
      leaflet.circleMarker([sample.lat, sample.lng], { radius: 3, color: "#2563eb", weight: 0, fillOpacity: 0.6, interactive: false }).addTo(group);
    }
    for (const branch of branches) {
      leaflet
        .marker([branch.lat, branch.lng], {
          keyboard: false,
          icon: leaflet.divIcon({ className: "", html: `<span style="display:block;width:12px;height:12px;background:${branch.inZone ? "#047857" : "#111827"};border:2px solid #fff"></span>`, iconSize: [12, 12], iconAnchor: [6, 6] }),
        })
        .bindTooltip(mapText(branch.name))
        .addTo(group);
    }
    for (const point of testPoints) {
      const colour = point.inside === null ? "#6b7280" : point.inside ? "#16a34a" : "#dc2626";
      leaflet.circleMarker([point.lat, point.lng], { radius: 8, color: colour, weight: 3, fillOpacity: 0.3, interactive: false }).addTo(group);
    }
  }, [ready, samples, branches, testPoints]);

  // Re-centre on the outline when asked (first load, an import).
  useEffect(() => {
    const leaflet = L.current;
    if (!ready || !leaflet || !map.current) return;
    const points = latest.current.outline;
    if (points.length >= 2) {
      map.current.fitBounds(leaflet.latLngBounds(points), { padding: [24, 24] });
    } else {
      map.current.setView([latest.current.centre.lat, latest.current.centre.lng], 12);
    }
  }, [ready, fitKey]);

  return (
    <div
      ref={holder}
      className={`h-[520px] w-full overflow-hidden rounded-2xl border border-black/10 ${mode === "draw" || mode === "test" ? "cursor-crosshair" : ""}`}
      data-testid="zone-map"
    />
  );
}
