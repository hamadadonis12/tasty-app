import { cookies } from "next/headers";
import { NextResponse, type NextRequest } from "next/server";

import { API_BASE_URL, SESSION_COOKIE } from "@/lib/api";
import { traceHeaders } from "@/lib/trace";

/**
 * The driver's photo of a hand-over (feature #41), opened through the console
 * like failed-delivery evidence: fetched with the administrator's own session
 * on the server, so the API's permission check and audit entry apply, the
 * token never reaches the browser, and no link signed for the API's internal
 * host is ever handed to it.
 */
export async function GET(
  _request: NextRequest,
  { params }: { params: Promise<{ delivery: string }> },
): Promise<NextResponse> {
  const { delivery } = await params;
  const token = (await cookies()).get(SESSION_COOKIE)?.value;

  if (!token || API_BASE_URL === "" || !/^[0-9a-f-]{36}$/i.test(delivery)) {
    return new NextResponse(null, { status: 404 });
  }

  const upstream = await fetch(`${API_BASE_URL}/admin/deliveries/${delivery}/proof-photo`, {
    headers: { ...(await traceHeaders()), Authorization: `Bearer ${token}`, Accept: "*/*" },
    cache: "no-store",
    signal: AbortSignal.timeout(30_000),
  }).catch(() => null);

  if (upstream === null || !upstream.ok || upstream.body === null) {
    return new NextResponse(null, { status: upstream?.status === 403 ? 403 : 404 });
  }

  return new NextResponse(upstream.body, {
    status: 200,
    headers: {
      "Content-Type": upstream.headers.get("Content-Type") ?? "image/jpeg",
      "Content-Disposition": "inline",
      "Cache-Control": "no-store, private",
    },
  });
}
