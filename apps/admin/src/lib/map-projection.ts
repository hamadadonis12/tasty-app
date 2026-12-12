/**
 * Places points on a plain drawing of the area (close-out: live operations
 * map).
 *
 * There is no map background: tiles from a maps provider need a billed key,
 * and a picture of streets that might be wrong is worse than none. The map
 * shows where things are relative to each other - restaurants, drop-off
 * areas, drivers - fitted to the space they take up, with north up and
 * distances in proportion (east-west shrunk by the latitude, as on a real
 * map).
 */
export type LatLng = { lat: number; lng: number };

export type Projection = {
  width: number;
  height: number;
  /** The point in drawing units, or null when it has no coordinates. */
  place: (point: LatLng | null | undefined) => { x: number; y: number } | null;
  /** About how many kilometres the drawing's width covers. */
  widthKm: number;
};

const KM_PER_DEGREE = 111.32;

export function project(points: (LatLng | null | undefined)[], width = 800, height = 500, padding = 24): Projection {
  const known = points.filter((p): p is LatLng => p != null && Number.isFinite(p.lat) && Number.isFinite(p.lng));

  if (known.length === 0) {
    return { width, height, place: () => null, widthKm: 0 };
  }

  const lats = known.map((p) => p.lat);
  const lngs = known.map((p) => p.lng);
  const midLat = (Math.min(...lats) + Math.max(...lats)) / 2;
  const shrink = Math.cos((midLat * Math.PI) / 180);

  // At least about a kilometre across, so a single point is not blown up.
  const minSpan = 0.01;
  const spanX = Math.max((Math.max(...lngs) - Math.min(...lngs)) * shrink, minSpan);
  const spanY = Math.max(Math.max(...lats) - Math.min(...lats), minSpan);
  const scale = Math.min((width - 2 * padding) / spanX, (height - 2 * padding) / spanY);

  const centreX = ((Math.max(...lngs) + Math.min(...lngs)) / 2) * shrink;
  const centreY = (Math.max(...lats) + Math.min(...lats)) / 2;

  return {
    width,
    height,
    place: (point) => {
      if (point == null || !Number.isFinite(point.lat) || !Number.isFinite(point.lng)) return null;
      return {
        x: Math.round((width / 2 + (point.lng * shrink - centreX) * scale) * 10) / 10,
        y: Math.round((height / 2 - (point.lat - centreY) * scale) * 10) / 10,
      };
    },
    widthKm: Math.round(((width / scale) * KM_PER_DEGREE) * 10) / 10,
  };
}
