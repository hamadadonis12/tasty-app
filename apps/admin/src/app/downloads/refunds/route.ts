import type { NextRequest, NextResponse } from "next/server";

import { getLocale } from "@/lib/i18n/server";
import { streamFromApi } from "@/lib/download";

/** The Refunds list as a spreadsheet, with the page's filters. */
export async function GET(request: NextRequest): Promise<NextResponse> {
  const query = new URLSearchParams();
  const allowed: Record<string, RegExp> = { status: /^(approval|provider|failed|refunded|refused)$/, who_pays: /^(tastylife|restaurant|driver)$/, day: /^(today|week)$/ };
  for (const [name, pattern] of Object.entries(allowed)) {
    const value = request.nextUrl.searchParams.get(name)?.trim();
    if (value && pattern.test(value)) query.set(name, value);
  }

  return streamFromApi(`/admin/refunds.csv?${query}`, "refunds.csv", await getLocale());
}
