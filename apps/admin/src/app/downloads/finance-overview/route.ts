import type { NextRequest, NextResponse } from "next/server";

import { getLocale } from "@/lib/i18n/server";
import { streamFromApi } from "@/lib/download";

/** The finance overview as a spreadsheet (close-out). Only the period is passed on. */
export async function GET(request: NextRequest): Promise<NextResponse> {
  const query = new URLSearchParams();
  for (const name of ["from", "to"]) {
    const value = request.nextUrl.searchParams.get(name)?.trim();
    if (value && /^\d{4}-\d{2}-\d{2}$/.test(value)) query.set(name, value);
  }

  return streamFromApi(`/admin/finance/overview.csv?${query}`, "finance-overview.csv", await getLocale());
}
