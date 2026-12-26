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

  if (!token || API_BASE_URL === "") return new NextResponse(null, { status: 404 });

  // Every statement in one sheet (Payments, "Download all"): built here from
  // the same list the page shows, so the figures match the page exactly.
  if (kind === "statements") {
    const restaurant = query.get("restaurant") ?? "";
    if (!/^[0-9a-f-]{36}$/i.test(restaurant)) return new NextResponse(null, { status: 404 });
    return statementsCsv(restaurant, token);
  }

  if (!BRANCH.test(branch)) return new NextResponse(null, { status: 404 });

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

type StatementLine = {
  number: string;
  currency: string;
  period_start: string;
  period_end: string;
  line_count: number;
  gross_minor: number;
  commission_minor: number;
  adjustments_minor: number;
  net_minor: number;
  status: string;
  paid_at: string | null;
  payment_reference: string | null;
};

async function statementsCsv(restaurant: string, token: string): Promise<NextResponse> {
  const rows: StatementLine[] = [];
  for (let page = 1; page <= 20; page++) {
    const answer = await fetch(`${API_BASE_URL}/owner/restaurants/${restaurant}/statements?page=${page}&per_page=100`, {
      headers: { ...(await traceHeaders()), Authorization: `Bearer ${token}`, Accept: "application/json" },
      cache: "no-store",
      signal: AbortSignal.timeout(30_000),
    }).catch(() => null);
    if (answer === null || !answer.ok) return new NextResponse(null, { status: answer?.status === 403 ? 403 : 404 });
    const body = (await answer.json()) as { data: StatementLine[]; meta?: { last_page?: number } };
    rows.push(...body.data);
    if (!body.meta?.last_page || page >= body.meta.last_page) break;
  }

  const amount = (minor: number) => (minor / 100).toFixed(2);
  const cell = (value: string | number | null) => {
    const text = value === null ? "" : String(value);
    return /[",\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
  };
  const header = ["Statement", "From", "To", "Orders", "Sales", "TastyLife fee", "Adjustments", "To you", "Currency", "Status", "Paid on", "Payment reference"];
  const lines = rows.map((r) =>
    [r.number, r.period_start.slice(0, 10), r.period_end.slice(0, 10), r.line_count, amount(r.gross_minor), amount(-r.commission_minor), amount(r.adjustments_minor), amount(r.net_minor), r.currency, r.status, r.paid_at?.slice(0, 10) ?? "", r.payment_reference ?? ""]
      .map(cell)
      .join(","),
  );

  return new NextResponse(`\uFEFF${[header.join(","), ...lines].join("\r\n")}\r\n`, {
    status: 200,
    headers: {
      "Content-Type": "text/csv; charset=UTF-8",
      "Content-Disposition": 'attachment; filename="tastylife-statements.csv"',
      "Cache-Control": "no-store, private",
    },
  });
}
