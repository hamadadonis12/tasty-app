/**
 * Where the live map's pictures come from. A dark basemap by default (CARTO
 * "dark matter", free with attribution for modest use); a provider under
 * contract is set with FLEET_MAP_TILE_URL and FLEET_MAP_ATTRIBUTION, and must
 * also be allowed in Caddy's FLEET_MAP_TILE_ORIGINS (deploy/Caddyfile), or
 * the browser refuses it.
 */
export function mapTiles(): { tileUrl: string; attribution: string } {
  const url = process.env.FLEET_MAP_TILE_URL?.trim();

  return {
    tileUrl: url && /^https:\/\/[^\s]+\{z\}[^\s]*$/.test(url) ? url : "https://{s}.basemaps.cartocdn.com/dark_all/{z}/{x}/{y}{r}.png",
    attribution:
      process.env.FLEET_MAP_ATTRIBUTION?.trim() ||
      '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> &copy; <a href="https://carto.com/attributions">CARTO</a>',
  };
}

/** Kinshasa, where the map opens before any driver is on it. */
export const DEFAULT_CENTRE: [number, number] = [-4.3217, 15.3125];
