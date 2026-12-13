import { cookies } from "next/headers";
import { NextResponse, type NextRequest } from "next/server";

import { API_BASE_URL, SESSION_COOKIE } from "@/lib/api";
import { getLocale } from "@/lib/i18n/server";
import { traceHeaders } from "@/lib/trace";

const DAY = /^\d{4}-\d{2}-\d{2}$/;
const BRANCH = /^([0-9a-f-]{36}|all)$/i;

/**
 * Spreadsheets from the restaurant portal: the sales report
 * (/downloads/report?branch=&from=&to=) and the menu (/downloads/menu?branch=).
 *
 * Fetched with the person's own session on this server and passed through,
 * as statements are, so the API's permission checks apply and the token
 * never reaches the browser.
 */
export async function GET(request: NextRequest, { params }: { params: Promise<{ kind: string }> }): Promise<NextResponse> {
  const { kind } = await params;
  const query = request.nextUrl.searchParams;
  const branch = query.get("branch") ?? "";
  const token = (await cookies()).get(SESSION_COOKIE)?.value;

  if (!token || API_BASE_URL === "" || !BRANCH.test(branch)) return new NextResponse(null, { status: 404 });

  let path: string;
  if (kind === "report") {
    const range = new URLSearchParams();
    for (const key of ["from", "to"]) {
      const value = query.get(key);
      if (value && DAY.test(value)) range.set(key, value);
    }
    path = `/owner/branches/${branch}/reports/export${range.size > 0 ? `?${range}` : ""}`;
  } else if (kind === "menu" && branch !== "all") {
    path = `/owner/branches/${branch}/menu/export`;
  } else {
    return new NextResponse(null, { status: 404 });
  }

  const upstream = await fetch(`${API_BASE_URL}${path}`, {
    headers: { ...(await traceHeaders()), Authorization: `Bearer ${token}`, Accept: "text/csv, application/json",
      // Headings in the portal's language.
      "Accept-Language": await getLocale(),
    },
    cache: "no-store",
    signal: AbortSignal.timeout(30_000),
  }).catch(() => null);

  // Dates the API refuses (backwards, more than a year): back to the
  // reports page, which says why beside the dates, instead of a bare
  // "not found" (staging report, S10).
  if (upstream !== null && upstream.status === 422 && kind === "report") {
    const back = new URL("/reports", request.nextUrl);
    for (const key of ["from", "to"]) {
      const value = query.get(key);
      if (value && DAY.test(value)) back.searchParams.set(key, value);
    }
    return NextResponse.redirect(back, 303);
  }

  if (upstream === null || !upstream.ok || upstream.body === null) {
    return new NextResponse(null, { status: upstream?.status === 403 ? 403 : 404 });
  }

  return new NextResponse(upstream.body, {
    status: 200,
    headers: {
      "Content-Type": upstream.headers.get("Content-Type") ?? "text/csv; charset=UTF-8",
      "Content-Disposition": upstream.headers.get("Content-Disposition") ?? "attachment",
      "Cache-Control": "no-store, private",
    },
  });
}
