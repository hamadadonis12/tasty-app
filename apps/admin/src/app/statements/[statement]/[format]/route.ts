import { cookies } from "next/headers";
import { NextResponse, type NextRequest } from "next/server";

import { API_BASE_URL, SESSION_COOKIE } from "@/lib/api";
import { traceHeaders } from "@/lib/trace";

/**
 * A settlement statement as a PDF or CSV (audit G-110).
 *
 * Fetched with the administrator's own session on the server and passed
 * through, so the API's permission check applies and the token never reaches
 * the browser.
 */
export async function GET(
  _request: NextRequest,
  { params }: { params: Promise<{ statement: string; format: string }> },
): Promise<NextResponse> {
  const { statement, format } = await params;
  const token = (await cookies()).get(SESSION_COOKIE)?.value;

  if (!token || API_BASE_URL === "" || !/^[0-9a-f-]{36}$/i.test(statement) || (format !== "pdf" && format !== "csv")) {
    return new NextResponse(null, { status: 404 });
  }

  const upstream = await fetch(`${API_BASE_URL}/admin/statements/${statement}/download?format=${format}`, {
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
      "Content-Disposition": upstream.headers.get("Content-Disposition") ?? "attachment",
      "Cache-Control": "no-store, private",
    },
  });
}
