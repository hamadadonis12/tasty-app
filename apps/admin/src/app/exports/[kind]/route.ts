import { cookies } from "next/headers";
import { NextResponse, type NextRequest } from "next/server";

import { API_BASE_URL, SESSION_COOKIE } from "@/lib/api";
import { EXPORT_FILTERS, isExportKind } from "@/lib/exports";
import { getLocale } from "@/lib/i18n/server";
import { traceHeaders } from "@/lib/trace";

/**
 * A list as a spreadsheet file (tracker G-129).
 *
 * Fetched with the administrator's own session on the server and streamed
 * straight through, so the API's permission checks and audit entry apply,
 * the token never reaches the browser, and a large file is never held here
 * whole. Only the list's own filters are passed on.
 */
export async function GET(request: NextRequest, { params }: { params: Promise<{ kind: string }> }): Promise<NextResponse> {
  const { kind } = await params;
  const token = (await cookies()).get(SESSION_COOKIE)?.value;

  if (!token || API_BASE_URL === "" || !isExportKind(kind)) {
    return new NextResponse(null, { status: 404 });
  }

  const query = new URLSearchParams();
  for (const name of EXPORT_FILTERS[kind]) {
    const value = request.nextUrl.searchParams.get(name)?.trim();
    if (value) query.set(name, value.slice(0, 120));
  }

  // Waits at most 30 seconds for the file to start; once rows flow, a large
  // file may take as long as it takes.
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), 30_000);

  const upstream = await fetch(`${API_BASE_URL}/admin/exports/${kind}?${query}`, {
    headers: {
      ...(await traceHeaders()),
      Authorization: `Bearer ${token}`,
      Accept: "text/csv, application/json",
      // The console's own language: the person's choice, else their
      // browser's (staging report, S18). Only the cookie was read, so an
      // English browser with no choice made got French headings.
      "Accept-Language": await getLocale(),
    },
    cache: "no-store",
    signal: controller.signal,
  })
    .catch(() => null)
    .finally(() => clearTimeout(timer));

  if (upstream === null) {
    return new NextResponse("TastyLife could not be reached. Try again in a moment.", {
      status: 502,
      headers: { "Content-Type": "text/plain; charset=utf-8" },
    });
  }

  if (!upstream.ok || upstream.body === null) {
    // Say why (a period too long, no permission) instead of a blank page.
    const payload = (await upstream.json().catch(() => ({}))) as { error?: { message?: string; details?: Record<string, unknown> } };
    const fields = Object.values(payload.error?.details ?? {})
      .flat()
      .filter((v): v is string => typeof v === "string");
    const message = [payload.error?.message, ...fields].filter(Boolean).join(" ") || "The file could not be made.";

    return new NextResponse(message, { status: upstream.status, headers: { "Content-Type": "text/plain; charset=utf-8" } });
  }

  return new NextResponse(upstream.body, {
    status: 200,
    headers: {
      "Content-Type": upstream.headers.get("Content-Type") ?? "text/csv; charset=UTF-8",
      "Content-Disposition": upstream.headers.get("Content-Disposition") ?? `attachment; filename="tastylife-${kind}.csv"`,
      "Cache-Control": "no-store, private",
    },
  });
}
