"use client";

import { useEffect, useRef, useState } from "react";
import type * as Leaflet from "leaflet";

import { useT } from "@/components/i18n-provider";

/**
 * Pick a branch's spot on a map (staging report, S13) instead of typing
 * latitude and longitude. Leaflet with OpenStreetMap tiles, as the admin
 * console's zone map. A click puts the pin, another click moves it. Drawn
 * as a circle, so no marker picture is downloaded.
 *
 * Where Leaflet cannot run (tests, a blocked tile server) the typed boxes
 * beside it still work.
 */
export function BranchMapPicker({
  tileUrl,
  attribution,
  centre,
  value,
  onPick,
}: {
  tileUrl: string;
  attribution: string;
  centre: { lat: number; lng: number };
  value: { lat: number; lng: number } | null;
  onPick: (point: { lat: number; lng: number }) => void;
}) {
  const t = useT();
  const holder = useRef<HTMLDivElement | null>(null);
  const L = useRef<typeof Leaflet | null>(null);
  const map = useRef<Leaflet.Map | null>(null);
  const pin = useRef<Leaflet.CircleMarker | null>(null);
  const pick = useRef(onPick);
  const [ready, setReady] = useState(false);

  useEffect(() => {
    pick.current = onPick;
  });

  useEffect(() => {
    let cancelled = false;

    void Promise.all([import("leaflet"), import("leaflet/dist/leaflet.css")])
      .then(([module]) => {
        if (cancelled || holder.current === null || map.current !== null) return;
        const leaflet = (module as unknown as { default?: typeof Leaflet }).default ?? (module as unknown as typeof Leaflet);
        L.current = leaflet;
        const m = leaflet.map(holder.current).setView([centre.lat, centre.lng], 13);
        leaflet.tileLayer(tileUrl, { maxZoom: 19, attribution }).addTo(m);
        m.on("click", (event: Leaflet.LeafletMouseEvent) => {
          pick.current({ lat: round(event.latlng.lat), lng: round(event.latlng.lng) });
        });
        map.current = m;
        setReady(true);
      })
      .catch(() => undefined);

    return () => {
      cancelled = true;
      map.current?.remove();
      map.current = null;
      pin.current = null;
    };
    // Made once; the effect below moves the pin.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  useEffect(() => {
    const leaflet = L.current;
    const m = map.current;
    if (!ready || !leaflet || !m) return;

    if (value === null) {
      pin.current?.remove();
      pin.current = null;
      return;
    }

    if (pin.current === null) {
      pin.current = leaflet
        .circleMarker([value.lat, value.lng], { radius: 9, color: "#101828", weight: 3, fillColor: "#f97316", fillOpacity: 1 })
        .addTo(m);
    } else {
      pin.current.setLatLng([value.lat, value.lng]);
    }
  }, [ready, value]);

  return (
    <div className="space-y-1">
      <div
        ref={holder}
        role="application"
        aria-label={t("setup.mapLabel")}
        className="relative isolate z-0 h-64 w-full overflow-hidden rounded-xl border border-line-strong bg-muted"
      />
      <p className="text-xs text-black/65">{t("setup.mapHint")}</p>
    </div>
  );
}

/** About 1 m: enough for a door, without false precision. */
function round(value: number): number {
  return Math.round(value * 100_000) / 100_000;
}
