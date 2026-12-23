import { redirect } from "next/navigation";

/** Moved to Refunds, under Operations (portal redesign, Dec 2026): one place for every refund. */
export default async function PaymentsOwedBackMoved({ searchParams }: { searchParams: Promise<{ filter?: string }> }) {
  const filter = (await searchParams).filter;
  redirect(filter ? `/refunds?filter=${encodeURIComponent(filter)}` : "/refunds");
}
