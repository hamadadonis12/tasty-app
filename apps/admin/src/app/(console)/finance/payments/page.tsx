import Link from "next/link";

import { ActionForm, Field } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { ApiError, apiPage, money, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import { markRefundedByHand } from "@/lib/operations-actions";
import type { PaymentOwedBack } from "@/lib/operations-types";

export const dynamic = "force-dynamic";

const FILTERS = ["refund_due", "late_success", "refund_failed"] as const;
type Filter = (typeof FILTERS)[number];

/**
 * Payments whose money has to go back to the customer (review F11): a
 * provider approval that arrived after the order expired or was cancelled
 * (refunded automatically), refunds still running, and refunds the provider
 * refused, which operations settles by hand.
 */
export default async function PaymentsOwedBackPage({ searchParams }: { searchParams: Promise<{ filter?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const asked = (await searchParams).filter;
  const filter: Filter = FILTERS.includes(asked as Filter) ? (asked as Filter) : "refund_due";
  let payments: PaymentOwedBack[];

  try {
    ({ items: payments } = await apiPage<PaymentOwedBack>(`/admin/payments?filter=${filter}`));
  } catch (error) {
    return <LoadFailure what={t("ops.paymentsOwedBack")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const labels: Record<Filter, string> = {
    refund_due: t("ops.filterRefundDue"),
    late_success: t("ops.filterLateSuccess"),
    refund_failed: t("ops.filterRefundFailed"),
  };

  return (
    <>
      <Link href="/finance" className="text-sm underline">{t("ops.finance")}</Link>
      <h1 className="text-xl font-semibold">{t("ops.paymentsOwedBack")}</h1>
      <p className="text-sm text-black/70">{t("ops.paymentsOwedBackNote")}</p>

      <Card
        title={labels[filter]}
        action={
          <span className="flex gap-3 text-sm">
            {FILTERS.map((f) => (
              <Link key={f} href={`/finance/payments?filter=${f}`} className={f === filter ? "font-semibold" : "underline"}>
                {labels[f]}
              </Link>
            ))}
          </span>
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
                <td className="py-2 pr-3">{p.order_reference ?? "—"}</td>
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
