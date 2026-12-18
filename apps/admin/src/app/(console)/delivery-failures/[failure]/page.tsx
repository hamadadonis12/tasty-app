import Link from "next/link";

import { DecisionForm } from "@/components/decision-form";
import { LoadFailure } from "@/components/load-failure";
import { RevealPhone } from "@/components/reveal-phone";
import { Card, Pill } from "@/components/ui";
import { ApiError, api, money, shortDateTime } from "@/lib/api";
import { resolveFailure } from "@/lib/decision-actions";
import { mayRevealPhone } from "@/lib/contact";
import { getLocale, getT } from "@/lib/i18n/server";
import { currentUser } from "@/lib/session";
import { codeLabel } from "@/lib/labels";
import type { DeliveryFailure } from "@/lib/types";
import { PageHeader } from "@/components/page";

export const dynamic = "force-dynamic";

/**
 * One failed delivery. The customer's phone number is masked as in the list
 * (NF-169); support presses "Show number" to call them, which needs its own
 * permission and is recorded in the audit trail.
 */
export default async function DeliveryFailurePage({ params }: { params: Promise<{ failure: string }> }) {
  const { failure: id } = await params;
  const t = await getT();
  const locale = await getLocale();

  if (!/^[0-9a-f-]{36}$/i.test(id)) {
    return <LoadFailure what={t("failures.what")} detail={t("failures.notFound")} />;
  }

  let failure: DeliveryFailure;

  try {
    failure = await api<DeliveryFailure>(`/admin/delivery-failures/${id}`);
  } catch (error) {
    return <LoadFailure what={t("failures.what")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const phone = failure.order?.customer_phone ?? null;
  const reveal = mayRevealPhone((await currentUser())?.permissions ?? null);

  return (
    <>
      <PageHeader
        title={codeLabel(t, "failures.reason", failure.reason)}
        breadcrumbs={[{ label: t("failures.all"), href: "/delivery-failures" }]}
      />

      <Card>
        <div className="space-y-2 text-sm">
          <div className="flex flex-wrap items-center gap-2">
            <Pill tone={failure.status === "open" ? "warn" : "neutral"}>{t(`failures.status.${failure.status}`)}</Pill>
            <span className="text-black/65">{shortDateTime(failure.reported_at, locale)}</span>
            {failure.order && (
              <Link href={`/orders/${failure.order.id}`} className="underline">
                {failure.order.reference}
              </Link>
            )}
          </div>
          {failure.order && (
            <>
              <p>
                {t("failures.customer")}: {failure.order.customer_name ?? "—"}
              </p>
              <div>
                {t("failures.phone")}: <RevealPhone masked={phone} target="order" id={failure.order.id} allowed={reveal} />
              </div>
              <p className="text-xs text-black/65">{t("customers.contactAudited")}</p>
              <p className="text-black/70">
                {failure.order.restaurant ?? "—"} · {money(failure.order.total_centimes)} · {codeLabel(t, "payment", failure.order.payment_state)}
              </p>
            </>
          )}
          <p>
            {t("failures.driver")}: {failure.driver ?? "—"} · {t("failures.food")}: {t(`failures.food.${failure.food_instruction}`)}
          </p>
          {failure.note && <p className="italic text-black/70">“{failure.note}”</p>}
          <p className="text-black/65">
            {t("failures.customerTold")}: {failure.customer_message}
          </p>
          {failure.has_photo && (
            <a href={`/failure-evidence/${failure.id}`} target="_blank" rel="noreferrer" className="underline">
              {t("failures.photo")}
            </a>
          )}

          {failure.status === "open" ? (
            <div className="flex flex-wrap gap-4">
              {(["returned", "discarded"] as const).map((outcome) => (
                <DecisionForm key={outcome} action={resolveFailure} label={t(`failures.resolve.${outcome}`)} confirm className="flex flex-wrap items-end gap-2">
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
        </div>
      </Card>
    </>
  );
}
