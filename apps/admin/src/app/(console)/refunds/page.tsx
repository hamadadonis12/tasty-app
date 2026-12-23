import Link from "next/link";

import { ActionForm, Field } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
import { Card, Empty, Pill, Stat, StatRow, Table } from "@/components/ui";
import { ApiError, apiPage, money, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import { markRefundedByHand } from "@/lib/operations-actions";
import type { PaymentOwedBack } from "@/lib/operations-types";
import { PageHeader, ViewTabs } from "@/components/page";

export const dynamic = "force-dynamic";

const FILTERS = ["refund_due", "late_success", "refund_failed"] as const;
type Filter = (typeof FILTERS)[number];

/**
 * Refunds (portal redesign, Dec 2026): one page, under Operations, for every
 * payment whose money has to go back to the customer (review F11): a
 * provider approval that arrived after the order expired or was cancelled
 * (refunded automatically), refunds still running, and refunds the provider
 * refused, which operations settles by hand.
 */
export default async function RefundsPage({ searchParams }: { searchParams: Promise<{ filter?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const asked = (await searchParams).filter;
  const filter: Filter = FILTERS.includes(asked as Filter) ? (asked as Filter) : "refund_due";
  let payments: PaymentOwedBack[];
  // How many in each list, for the figures and the tabs. One request each;
  // a count that cannot be read shows as a dash rather than stopping the page.
  const counts: Partial<Record<Filter, number | null>> = {};

  try {
    const [shown, ...others] = await Promise.all([
      apiPage<PaymentOwedBack>(`/admin/payments?filter=${filter}`),
      ...FILTERS.filter((f) => f !== filter).map((f) =>
        apiPage<PaymentOwedBack>(`/admin/payments?filter=${f}`).then(
          (page) => [f, page.total] as const,
          () => [f, null] as const,
        ),
      ),
    ]);
    payments = shown.items;
    counts[filter] = shown.total ?? shown.items.length;
    for (const [f, total] of others) counts[f] = total;
  } catch (error) {
    return <LoadFailure what={t("nav.refunds")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }
  const count = (f: Filter) => (counts[f] === null || counts[f] === undefined ? "—" : String(counts[f]));

  const labels: Record<Filter, string> = {
    refund_due: t("ops.filterRefundDue"),
    late_success: t("ops.filterLateSuccess"),
    refund_failed: t("ops.filterRefundFailed"),
  };

  return (
    <>
      <PageHeader title={t("nav.refunds")} description={t("refunds.intro")} />

      <StatRow>
        <Stat label={t("ops.filterRefundDue")} value={count("refund_due")} href="/refunds?filter=refund_due" />
        <Stat label={t("ops.filterRefundFailed")} value={count("refund_failed")} href="/refunds?filter=refund_failed" tone={counts.refund_failed ? "bad" : undefined} />
        <Stat label={t("ops.filterLateSuccess")} value={count("late_success")} href="/refunds?filter=late_success" />
        <Stat label={t("refunds.howTitle")} value={t("refunds.howValue")} hint={t("refunds.howHint")} />
      </StatRow>

      <Card
        title={labels[filter]}
        action={
          <ViewTabs label={labels[filter]} items={FILTERS.map((f) => ({ href: `/refunds?filter=${f}`, label: labels[f], current: f === filter, count: counts[f] ?? undefined }))} />
        }
      >
        {payments.length === 0 ? (
          <Empty title={t("ops.noPaymentsOwedBack")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("ops.order")}</th>
                <th className="py-2 pr-3">{t("ops.amount")}</th>
                <th className="py-2 pr-3">{t("ops.when")}</th>
                <th className="py-2 pr-3">{t("ops.status")}</th>
                <th className="py-2 pr-3" />
              </tr>
            }
          >
            {payments.map((p) => (
              <tr key={p.id}>
                <td className="py-2 pr-3">{p.order_id ? <Link href={`/orders/${p.order_id}`} className="font-semibold underline-offset-2 hover:underline">{p.order_reference ?? "—"}</Link> : (p.order_reference ?? "—")}</td>
                <td className="py-2 pr-3 tabular-nums">{money(p.amount_minor, p.currency)}</td>
                <td className="py-2 pr-3">{shortDateTime(p.late_succeeded_at ?? p.refund_required_at, locale)}</td>
                <td className="py-2 pr-3">
                  {p.refunded_at ? (
                    <Pill tone="good">{t("ops.refunded")}</Pill>
                  ) : p.refund_failure_reason && p.refund_failure_reason !== "provider_error_retrying" ? (
                    <Pill tone="warn">{t("ops.refundRefused", { reason: p.refund_failure_reason })}</Pill>
                  ) : (
                    <Pill tone="neutral">{t("ops.refundPending")}</Pill>
                  )}
                </td>
                <td className="py-2 pr-3">
                  {settleableByHand(p) ? (
                    <details>
                      <summary className="cursor-pointer text-sm underline">{t("ops.refundedByHand")}</summary>
                      <p className="my-2 max-w-xs text-xs text-black/65">{t("ops.refundedByHandNote")}</p>
                      <ActionForm action={markRefundedByHand} submitLabel={t("ops.refundedByHand")}>
                        <input type="hidden" name="payment" value={p.id} />
                        <Field label={t("ops.refundReference")} name="reference" required />
                        <Field label={t("ops.note")} name="note" />
                      </ActionForm>
                    </details>
                  ) : null}
                </td>
              </tr>
            ))}
          </Table>
        )}
      </Card>
    </>
  );
}

/**
 * Owed back, not refunded, and not with the provider right now: refused, or
 * given up on after the retries (never while still being retried, or the
 * customer could be paid back twice).
 */
function settleableByHand(p: PaymentOwedBack): boolean {
  return (
    p.refund_required_at !== null &&
    p.refunded_at === null &&
    p.refund_requested_at === null &&
    p.refund_failure_reason !== null &&
    p.refund_failure_reason !== "provider_error_retrying"
  );
}
