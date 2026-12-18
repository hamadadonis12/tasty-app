import Link from "next/link";

import { DecisionForm } from "@/components/decision-form";
import { Card, Empty, Pill, StatStrip } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, apiPage, money, shortDateTime, countText, countsOf } from "@/lib/api";
import { resolveFailure } from "@/lib/decision-actions";
import type { DeliveryFailure } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";
import { codeLabel } from "@/lib/labels";
import { PageHeader, ViewTabs } from "@/components/page";

export const dynamic = "force-dynamic";

/**
 * Failed deliveries (audit G-131).
 *
 * A driver at the door who cannot hand the food over reports it with a
 * reason and, where it helps, a photo; they are released at once and the
 * customer is told. Here operations decide what happened to the food. Closing
 * one cancels the order with its own reason, and an order paid online is
 * flagged for a refund.
 */
export default async function DeliveryFailuresPage({ searchParams }: { searchParams: Promise<{ status?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const { status = "open" } = await searchParams;

  let failures: Awaited<ReturnType<typeof apiPage<DeliveryFailure>>>;

  try {
    failures = await apiPage<DeliveryFailure>(`/admin/delivery-failures?status=${encodeURIComponent(status)}`);
  } catch (error) {
    return <LoadFailure what={t("failures.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const counts = await countsOf("/admin/delivery-failures", "status", ["open", "returned", "discarded"] as const);

  return (
    <>
      <PageHeader title={t("failures.title")} description={t("desc.delivery-failures")} />
      <StatStrip
        label={t("page.figures")}
        items={[
          { label: t("failures.status.open"), value: countText(counts["open"]), href: undefined, tone: "bad" as const },
          { label: t("failures.status.returned"), value: countText(counts["returned"]), href: undefined },
          { label: t("failures.status.discarded"), value: countText(counts["discarded"]), href: undefined },
        ]}
      />

      <ViewTabs
        label={t("page.filters")}
        items={(["open", "returned", "discarded"] as const).map((s) => ({ href: `/delivery-failures?status=${s}`, label: t(`failures.status.${s}`), current: s === status }))}
      />

      <Card title={t("failures.title")}>
        {failures.items.length === 0 ? (
          <Empty title={t("failures.none")} />
        ) : (
          <ul className="space-y-4">
            {failures.items.map((failure) => (
              <li key={failure.id} className="space-y-2 border-b border-black/10 pb-4 text-sm">
                <div className="flex flex-wrap items-center gap-2">
                  <Pill tone={failure.status === "open" ? "warn" : "neutral"}>{codeLabel(t, "failures.reason", failure.reason)}</Pill>
                  <span className="text-black/65">{shortDateTime(failure.reported_at, locale)}</span>
                  {failure.order && (
                    <Link href={`/orders/${failure.order.id}`} className="underline">
                      {failure.order.reference}
                    </Link>
                  )}
                </div>
                <p>
                  {t("failures.driver")}: {failure.driver ?? "—"} · {t("failures.food")}: {t(`failures.food.${failure.food_instruction}`)}
                </p>
                {failure.note && <p className="italic text-black/70">“{failure.note}”</p>}
                {failure.order && (
                  <p className="text-black/70">
                    {failure.order.restaurant ?? "—"} · {failure.order.customer_name ?? "—"} · {failure.order.customer_phone ?? "—"} ·{" "}
                    {money(failure.order.total_centimes)} · {codeLabel(t, "payment", failure.order.payment_state)}
                  </p>
                )}
                {/* The number is masked here (NF-169); the failure's own page shows it in full, audited. */}
                <Link href={`/delivery-failures/${failure.id}`} className="underline">
                  {t("failures.details")}
                </Link>
                <p className="text-black/65">
                  {t("failures.customerTold")}: {failure.customer_message}
                </p>
                {failure.has_photo && (
                  <a href={`/failure-evidence/${failure.id}`} target="_blank" rel="noreferrer" className="underline">
                    {t("failures.photo")}
                  </a>
                )}
                {failure.lat !== null && failure.lng !== null && (
                  <p className="text-xs text-black/60">
                    {t("failures.where", { lat: failure.lat.toFixed(5), lng: failure.lng.toFixed(5) })}
                  </p>
                )}

                {failure.status === "open" ? (
                  <div className="flex flex-wrap gap-4">
                    {(["returned", "discarded"] as const).map((outcome) => (
                      <DecisionForm
                        key={outcome}
                        action={resolveFailure}
                        label={t(`failures.resolve.${outcome}`)}
                        confirm
                        className="flex flex-wrap items-end gap-2"
                      >
                        <input type="hidden" name="failure" value={failure.id} />
                        <input type="hidden" name="outcome" value={outcome} />
                        <input name="note" placeholder={t("failures.note")} className="rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm" />
                      </DecisionForm>
                    ))}
                  </div>
                ) : (
                  <p className="text-black/65">
                    {t("failures.resolvedBy", { who: failure.resolved_by ?? "—", when: shortDateTime(failure.resolved_at, locale) })}
                    {failure.refund_due && ` · ${t("failures.refundDue")}`}
                  </p>
                )}
              </li>
            ))}
          </ul>
        )}
      </Card>
    </>
  );
}
