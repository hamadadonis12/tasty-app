import { cookies } from "next/headers";
import { NextResponse } from "next/server";

import { API_BASE_URL, SESSION_COOKIE } from "./api";
import { traceHeaders } from "./trace";

/**
 * A spreadsheet file from the API, streamed through with the administrator's
 * own session (same arrangement as the list downloads, app/exports): the
 * API's permission check and audit entry apply, and the token never reaches
 * the browser.
 */
export async function streamFromApi(path: string, fallbackName: string, language: string | undefined): Promise<NextResponse> {
  const token = (await cookies()).get(SESSION_COOKIE)?.value;
  if (!token || API_BASE_URL === "") return new NextResponse(null, { status: 404 });

  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), 30_000);
  const upstream = await fetch(`${API_BASE_URL}${path}`, {
    headers: {
      ...(await traceHeaders()),
      Authorization: `Bearer ${token}`,
      Accept: "text/csv, application/json",
      "Accept-Language": language === "en" ? "en" : "fr",
    },
    cache: "no-store",
    signal: controller.signal,
  })
    .catch(() => null)
    .finally(() => clearTimeout(timer));

  if (upstream === null) {
    return new NextResponse("TastyLife could not be reached. Try again in a moment.", { status: 502, headers: { "Content-Type": "text/plain; charset=utf-8" } });
  }

  if (!upstream.ok || upstream.body === null) {
    const payload = (await upstream.json().catch(() => ({}))) as { error?: { message?: string } };
    return new NextResponse(payload.error?.message ?? "The file could not be made.", { status: upstream.status, headers: { "Content-Type": "text/plain; charset=utf-8" } });
  }

  return new NextResponse(upstream.body, {
    status: 200,
    headers: {
      "Content-Type": upstream.headers.get("Content-Type") ?? "text/csv; charset=UTF-8",
      "Content-Disposition": upstream.headers.get("Content-Disposition") ?? `attachment; filename="${fallbackName}"`,
      "Cache-Control": "no-store, private",
    },
  });
}
