/**
 * Where the branch map's pictures come from (staging report, S13), as the
 * admin console's zone map does: OpenStreetMap's own tile server by default
 * (free, no key, fine for the few owners adding a branch), or the one set in
 * OWNER_MAP_TILE_URL. Another provider must also be allowed in Caddy's
 * OWNER_MAP_TILE_ORIGINS (deploy/Caddyfile), or the browser refuses it.
 */
export function mapTiles(): { tileUrl: string; attribution: string } {
  const url = process.env.OWNER_MAP_TILE_URL?.trim();

  return {
    tileUrl: url && /^https:\/\/[^\s]+\{z\}[^\s]*$/.test(url) ? url : "https://tile.openstreetmap.org/{z}/{x}/{y}.png",
    attribution: process.env.OWNER_MAP_ATTRIBUTION?.trim() || "&copy; OpenStreetMap contributors",
  };
}

/** Kinshasa, where the map opens before a spot is picked. */
export const DEFAULT_CENTRE = { lat: -4.3217, lng: 15.3125 };

/**
 * What is wrong with a typed position, in words the form can show
 * (staging report, S13); null when it is a real place on Earth.
 */
export function positionProblem(lat: string, lng: string): "missing" | "notNumber" | "latRange" | "lngRange" | null {
  if (lat.trim() === "" || lng.trim() === "") return "missing";
  const a = Number(lat.replace(",", "."));
  const b = Number(lng.replace(",", "."));
  if (!Number.isFinite(a) || !Number.isFinite(b)) return "notNumber";
  if (Math.abs(a) > 90) return "latRange";
  if (Math.abs(b) > 180) return "lngRange";
  return null;
}
