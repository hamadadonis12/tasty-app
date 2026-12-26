import { cookies } from "next/headers";
import { NextResponse, type NextRequest } from "next/server";

import { API_BASE_URL, SESSION_COOKIE } from "@/lib/api";
import { getLocale } from "@/lib/i18n/server";
import { traceHeaders } from "@/lib/trace";

/**
 * A weekly statement as a PDF or CSV, or every week as one CSV ("all").
 * The token stays in its httpOnly cookie: the file is fetched here, on the
 * server, and handed to the browser as a download.
 */
export async function GET(request: NextRequest, { params }: { params: Promise<{ week: string }> }): Promise<NextResponse> {
  const { week } = await params;
  const format = request.nextUrl.searchParams.get("format") === "csv" ? "csv" : "pdf";
  if (week !== "all" && !/^\d{4}-\d{2}-\d{2}$/.test(week)) return new NextResponse("Not found", { status: 404 });
  if (week === "all" && format !== "csv") return new NextResponse("Not found", { status: 404 });

  const token = (await cookies()).get(SESSION_COOKIE)?.value;
  if (!token) return new NextResponse("Sign in first", { status: 401 });

  const upstream = await fetch(`${API_BASE_URL}/fleet/statements/${week}/download?format=${format}`, {
    headers: { Authorization: `Bearer ${token}`, Accept: format === "pdf" ? "application/pdf" : "text/csv", "Accept-Language": await getLocale(), ...(await traceHeaders()) },
    cache: "no-store",
    signal: AbortSignal.timeout(20_000),
  }).catch(() => null);

  if (upstream === null || !upstream.ok) return new NextResponse("This file could not be made right now.", { status: upstream?.status === 404 ? 404 : 502 });

  return new NextResponse(await upstream.arrayBuffer(), {
    status: 200,
    headers: {
      "Content-Type": upstream.headers.get("Content-Type") ?? (format === "pdf" ? "application/pdf" : "text/csv"),
      "Content-Disposition": upstream.headers.get("Content-Disposition") ?? `attachment; filename="tastylife-${week}.${format}"`,
      "Cache-Control": "no-store",
    },
  });
}
