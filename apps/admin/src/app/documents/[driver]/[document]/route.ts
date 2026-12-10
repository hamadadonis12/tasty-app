import { cookies } from "next/headers";
import { NextResponse, type NextRequest } from "next/server";

import { API_BASE_URL, SESSION_COOKIE } from "@/lib/api";
import { traceHeaders } from "@/lib/trace";

/**
 * A driver's identity document, opened through the console (audit AP-02).
 *
 * The file is fetched with the administrator's own session on the server and
 * passed straight through, so the API's permission check and audit entry
 * apply, and the token never reaches the browser.
 */
export async function GET(
  _request: NextRequest,
  { params }: { params: Promise<{ driver: string; document: string }> },
): Promise<NextResponse> {
  const { driver, document } = await params;
  const token = (await cookies()).get(SESSION_COOKIE)?.value;

  if (!token || API_BASE_URL === "" || !/^[0-9a-f-]{36}$/i.test(driver) || !/^[0-9a-f-]{36}$/i.test(document)) {
    return new NextResponse(null, { status: 404 });
  }

  const upstream = await fetch(`${API_BASE_URL}/admin/drivers/${driver}/documents/${document}`, {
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
      "Content-Type": upstream.headers.get("Content-Type") ?? "application/octet-stream",
      // Shown in the browser, never cached on a shared machine.
      "Content-Disposition": "inline",
      "Cache-Control": "no-store, private",
    },
  });
}
