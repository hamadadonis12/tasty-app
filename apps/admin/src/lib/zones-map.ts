/**
 * Where the zone tool's map pictures come from (enterprise gaps A4).
 *
 * OpenStreetMap's own tile server by default: free, no key, and fine for a
 * handful of administrators (its usage policy asks for low traffic and the
 * credit shown on the map). For heavier use, point ADMIN_MAP_TILE_URL at a
 * tile provider and allow its address in Caddy's ADMIN_MAP_TILE_ORIGINS
 * (deploy/Caddyfile), or the browser will refuse the pictures.
 */
export function mapTiles(): { tileUrl: string; attribution: string } {
  const url = process.env.ADMIN_MAP_TILE_URL?.trim();

  return {
    tileUrl: url && /^https:\/\/[^\s]+\{z\}[^\s]*$/.test(url) ? url : "https://tile.openstreetmap.org/{z}/{x}/{y}.png",
    attribution: process.env.ADMIN_MAP_ATTRIBUTION?.trim() || "&copy; OpenStreetMap contributors",
  };
}
