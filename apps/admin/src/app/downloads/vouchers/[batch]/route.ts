import { NextResponse, type NextRequest } from "next/server";

import { getLocale } from "@/lib/i18n/server";
import { streamFromApi } from "@/lib/download";

/** A voucher batch's codes as a spreadsheet (close-out). The API audits each download. */
export async function GET(_request: NextRequest, { params }: { params: Promise<{ batch: string }> }): Promise<NextResponse> {
  const { batch } = await params;
  if (!/^[0-9a-f-]{36}$/i.test(batch)) return new NextResponse(null, { status: 404 });

  return streamFromApi(`/admin/vouchers/batches/${batch}/codes`, "vouchers.csv", await getLocale());
}
