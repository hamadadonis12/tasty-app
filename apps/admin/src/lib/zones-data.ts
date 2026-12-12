import { API_BASE_URL, sessionToken } from "./api";
import { traceHeaders } from "./trace";
import type { ZoneFeature } from "./zones-types";

/**
 * The shapes of a city's zones, drawn in grey behind the one being edited
 * (enterprise gaps A4). The API's export answers plain GeoJSON rather than
 * the usual { data } envelope, so it is read here rather than through api().
 * A failure only means no grey shapes: never a reason to fail the page.
 */
export async function zoneFeatures(cityId: string): Promise<ZoneFeature[]> {
  const token = await sessionToken();
  if (!token || API_BASE_URL === "" || !/^[0-9a-f-]{36}$/i.test(cityId)) return [];

  try {
    const response = await fetch(`${API_BASE_URL}/admin/zones/export?city_id=${cityId}`, {
      headers: { ...(await traceHeaders()), Accept: "application/json", Authorization: `Bearer ${token}` },
      cache: "no-store",
      signal: AbortSignal.timeout(15_000),
    });
    if (!response.ok) return [];
    const body = (await response.json()) as { features?: ZoneFeature[] };
    return Array.isArray(body.features) ? body.features : [];
  } catch {
    return [];
  }
}
