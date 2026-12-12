import { cookies } from "next/headers";
import { NextResponse, type NextRequest } from "next/server";

import { API_BASE_URL, SESSION_COOKIE } from "@/lib/api";
import { traceHeaders } from "@/lib/trace";

/**
 * Delivery zones as a GeoJSON file (enterprise gaps A4), for a GIS tool or a
 * backup: all zones, one city's (?city=) or one zone (?zone=). Fetched with
 * the administrator's own session on the server, so the token never reaches
 * the browser and the API's permission check applies.
 */
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

export async function GET(request: NextRequest): Promise<NextResponse> {
  const token = (await cookies()).get(SESSION_COOKIE)?.value;
  if (!token || API_BASE_URL === "") return new NextResponse(null, { status: 404 });

  const query = new URLSearchParams();
  const city = request.nextUrl.searchParams.get("city") ?? "";
  const zone = request.nextUrl.searchParams.get("zone") ?? "";
  if (UUID.test(city)) query.set("city_id", city);
  if (UUID.test(zone)) query.set("zone", zone);

  const upstream = await fetch(`${API_BASE_URL}/admin/zones/export?${query}`, {
    headers: { ...(await traceHeaders()), Authorization: `Bearer ${token}`, Accept: "application/json" },
    cache: "no-store",
    signal: AbortSignal.timeout(30_000),
  }).catch(() => null);

  if (upstream === null) {
    return new NextResponse("TastyLife could not be reached. Try again in a moment.", {
      status: 502,
      headers: { "Content-Type": "text/plain; charset=utf-8" },
    });
  }

  if (!upstream.ok) {
    const payload = (await upstream.json().catch(() => ({}))) as { error?: { message?: string } };
    return new NextResponse(payload.error?.message ?? "The file could not be made.", {
      status: upstream.status,
      headers: { "Content-Type": "text/plain; charset=utf-8" },
    });
  }

  return new NextResponse(await upstream.text(), {
    status: 200,
    headers: {
      "Content-Type": "application/geo+json; charset=utf-8",
      "Content-Disposition": `attachment; filename="${zone ? "delivery-zone" : "delivery-zones"}.geojson"`,
      "Cache-Control": "no-store, private",
    },
  });
}
