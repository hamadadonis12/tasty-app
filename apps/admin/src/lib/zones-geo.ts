/**
 * Shapes for the zone drawing tool (enterprise gaps A4), in the browser.
 *
 * The map works in [lat, lng] pairs; GeoJSON writes [lng, lat]. These
 * helpers convert between the two, read an imported .geojson file, and give
 * quick feedback while drawing (does the outline cross itself?). The API
 * checks everything again and decides: this is only so the person sees the
 * problem before pressing Preview.
 *
 * Kept free of Leaflet and React so it can be tested with plain Node.
 */

export type LatLng = [number, number];

export type PolygonGeometry = { type: "Polygon"; coordinates: number[][][] };

/** An outline (and any holes) as GeoJSON, closed, coordinates as [lng, lat]. */
export function toGeoJson(outline: LatLng[], holes: LatLng[][] = []): PolygonGeometry {
  const ring = (points: LatLng[]) => {
    const coords = points.map(([lat, lng]) => [round(lng), round(lat)]);
    if (coords.length > 0) coords.push([...coords[0]]);
    return coords;
  };

  return { type: "Polygon", coordinates: [ring(outline), ...holes.map(ring)] };
}

/** A GeoJSON polygon back to map points, without the repeated closing point. */
export function fromGeoJson(geometry: PolygonGeometry): { outline: LatLng[]; holes: LatLng[][] } {
  const rings = geometry.coordinates.map((ring) => {
    const points = ring.map(([lng, lat]) => [lat, lng] as LatLng);
    if (points.length > 1 && same(points[0], points[points.length - 1])) points.pop();
    return points;
  });

  return { outline: rings[0] ?? [], holes: rings.slice(1) };
}

export type ImportResult = { ok: true; geometry: PolygonGeometry; name: string | null } | { ok: false; problem: ImportProblem };

export type ImportProblem = "notJson" | "notPolygon" | "severalShapes" | "multiPart";

/**
 * Read the text of an imported file: a Polygon, a Feature holding one, or a
 * FeatureCollection holding exactly one. The feature's "name" property, if
 * any, is offered as the zone's name.
 */
export function readGeoJson(text: string): ImportResult {
  let parsed: unknown;
  try {
    parsed = JSON.parse(text);
  } catch {
    return { ok: false, problem: "notJson" };
  }

  let name: string | null = null;
  let node = parsed as Record<string, unknown> | null;

  if (node?.type === "FeatureCollection") {
    const features = Array.isArray(node.features) ? node.features : [];
    if (features.length !== 1) return { ok: false, problem: "severalShapes" };
    node = features[0] as Record<string, unknown>;
  }

  if (node?.type === "Feature") {
    const props = node.properties as Record<string, unknown> | null | undefined;
    name = typeof props?.name === "string" ? props.name : null;
    node = node.geometry as Record<string, unknown> | null;
  }

  if (node?.type === "MultiPolygon") return { ok: false, problem: "multiPart" };
  if (node?.type !== "Polygon" || !Array.isArray(node.coordinates) || !isRings(node.coordinates)) {
    return { ok: false, problem: "notPolygon" };
  }

  return { ok: true, geometry: { type: "Polygon", coordinates: node.coordinates }, name };
}

/** Whether any two edges of the closed outline cross (neighbours sharing a corner do not count). */
export function crossesItself(points: LatLng[]): boolean {
  const n = points.length;
  if (n < 4) return false;

  for (let i = 0; i < n; i++) {
    const a = points[i];
    const b = points[(i + 1) % n];
    for (let j = i + 1; j < n; j++) {
      if (j === i + 1 || (i === 0 && j === n - 1)) continue;
      const c = points[j];
      const d = points[(j + 1) % n];
      if (segmentsCross(a, b, c, d)) return true;
    }
  }

  return false;
}

/** The middle of each edge, where the editor offers to add a corner. */
export function midpoints(points: LatLng[]): { after: number; at: LatLng }[] {
  if (points.length < 2) return [];
  return points.map((p, i) => {
    const q = points[(i + 1) % points.length];
    return { after: i, at: [(p[0] + q[0]) / 2, (p[1] + q[1]) / 2] as LatLng };
  });
}

/** Read "lat, lng" typed by a person (e.g. copied from a map). */
export function parsePoint(text: string): LatLng | null {
  const match = text.trim().match(/^(-?\d+(?:\.\d+)?)\s*[,; ]\s*(-?\d+(?:\.\d+)?)$/);
  if (!match) return null;
  const lat = Number(match[1]);
  const lng = Number(match[2]);
  if (Math.abs(lat) > 90 || Math.abs(lng) > 180) return null;
  return [lat, lng];
}

function segmentsCross(p1: LatLng, p2: LatLng, p3: LatLng, p4: LatLng): boolean {
  const d1 = cross(p3, p4, p1);
  const d2 = cross(p3, p4, p2);
  const d3 = cross(p1, p2, p3);
  const d4 = cross(p1, p2, p4);
  return ((d1 > 0 && d2 < 0) || (d1 < 0 && d2 > 0)) && ((d3 > 0 && d4 < 0) || (d3 < 0 && d4 > 0));
}

function cross(a: LatLng, b: LatLng, c: LatLng): number {
  return (b[1] - a[1]) * (c[0] - a[0]) - (b[0] - a[0]) * (c[1] - a[1]);
}

function isRings(value: unknown[]): value is number[][][] {
  return value.every(
    (ring) =>
      Array.isArray(ring) &&
      ring.every((p) => Array.isArray(p) && p.length >= 2 && typeof p[0] === "number" && typeof p[1] === "number"),
  );
}

function same(a: LatLng, b: LatLng): boolean {
  return Math.abs(a[0] - b[0]) < 1e-9 && Math.abs(a[1] - b[1]) < 1e-9;
}

function round(value: number): number {
  return Math.round(value * 1e7) / 1e7;
}
