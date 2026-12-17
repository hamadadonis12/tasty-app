/**
 * Where the live map's pictures come from. OpenStreetMap's own tile server by
 * default, as in the admin console and the restaurant portal: free, no key,
 * and fine for a fleet's few dispatchers (its usage policy asks for low
 * traffic and the credit shown on the map). CARTO's basemaps, the first
 * default, now answer every request without a key with an "API key required"
 * picture (staging check, 18 Dec 2026).
 *
 * A provider under contract is set with FLEET_MAP_TILE_URL and
 * FLEET_MAP_ATTRIBUTION, and must also be allowed in Caddy's
 * FLEET_MAP_TILE_ORIGINS (deploy/Caddyfile), or the browser refuses it.
 */
export const DEFAULT_TILE_URL = "https://tile.openstreetmap.org/{z}/{x}/{y}.png";

export function mapTiles(): { tileUrl: string; attribution: string } {
  const url = process.env.FLEET_MAP_TILE_URL?.trim();

  return {
    tileUrl: url && /^https:\/\/[^\s]+\{z\}[^\s]*$/.test(url) ? url : DEFAULT_TILE_URL,
    attribution:
      process.env.FLEET_MAP_ATTRIBUTION?.trim() || '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
  };
}

/** Kinshasa, where the map opens before any driver is on it. */
export const DEFAULT_CENTRE: [number, number] = [-4.3217, 15.3125];
