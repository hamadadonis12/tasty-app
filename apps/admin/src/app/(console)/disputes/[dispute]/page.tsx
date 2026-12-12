import { ActionForm, Choice, Field } from "@/components/action-form";
import { DeliveryProof } from "@/components/delivery-proof";
import { DisputePhotos } from "@/components/dispute-photos";
import { LoadFailure } from "@/components/load-failure";
import { Card, Pill, Table } from "@/components/ui";
import { ApiError, api, money, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";
import { commentOnDispute, moveDispute } from "@/lib/operations-actions";
import type { Dispute } from "@/lib/operations-types";
import type { AdminOrderDetail, DeliveryProof as DeliveryProofData } from "@/lib/types";
import { ActionLink, PageHeader } from "@/components/page";

export const dynamic = "force-dynamic";

const TONE = { open: "warn", investigating: "info", resolved: "good", rejected: "neutral" } as const;

/**
 * One dispute: what was claimed, its full trail, and the resolution
 * (audit G-123). A refund or credit becomes an adjustment on the
 * restaurant's next statement; nothing is paid from here.
 */
export default async function DisputePage({ params }: { params: Promise<{ dispute: string }> }) {
  const { dispute: id } = await params;
  const t = await getT();
  const locale = await getLocale();
  let d: Dispute;

  try {
    d = await api<Dispute>(`/admin/disputes/${id}`);
  } catch (error) {
    return <LoadFailure what={t("ops.disputes")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const open = d.status === "open" || d.status === "investigating";

  /*
   * The driver's photo of the hand-over (feature #41), read from the order:
   * "it never arrived" is the question it answers. A reviewer without access
   * to orders simply does not see it.
   */
  let proofs: { id: string; proof: DeliveryProofData | null | undefined }[] = [];
  if (d.order_id) {
    try {
      const order = await api<AdminOrderDetail>(`/admin/orders/${encodeURIComponent(d.order_id)}`);
      proofs = order.deliveries.filter((x) => x.proof).map((x) => ({ id: x.id, proof: x.proof }));
    } catch {
      proofs = [];
    }
  }

  return (
    <>
      <PageHeader
        title={t("ops.disputeOn", { reference: d.order_reference ?? "" })}
        breadcrumbs={[{ label: t("ops.disputes"), href: "/disputes" }]}
        badges={<Pill tone={TONE[d.status]}>{t(`ops.disputeStatus.${d.status}`)}</Pill>}
        description={<>{d.restaurant} · {t(d.opened_by_party === "customer" ? "ops.customer" : "ops.restaurant")} · {d.reason}</>}
        actions={d.order_id ? <ActionLink href={`/orders/${d.order_id}`}>{t("ops.openOrder")}</ActionLink> : undefined}
      />
      {d.description && <blockquote className="border-l-4 border-black/10 pl-3 text-sm">{d.description}</blockquote>}

      {/* The support case opened with a customer's report, and when it is due an answer (plan S2). */}
      {d.case && (
        <p className="flex flex-wrap items-center gap-2 text-sm">
          <span className="font-medium">{t("ops.disputeCase", { reference: d.case.reference })}</span>
          {d.case.first_response_at ? (
            <span className="text-black/70">{t("ops.disputeAnswered", { when: shortDateTime(d.case.first_response_at, locale) })}</span>
          ) : d.case.respond_by ? (
            <span className="text-black/70">{t("ops.disputeReplyBy", { when: shortDateTime(d.case.respond_by, locale) })}</span>
          ) : null}
          {d.case.response_breached && <Pill tone="bad">{t("ops.disputeReplyOverdue")}</Pill>}
        </p>
      )}

      {((d.items ?? []).length > 0 || d.claimed_minor != null) && (
        <Card title={t("help.whatWasReported")}>
          {(d.items ?? []).length > 0 && (
            <ul className="mb-2 text-sm">
              {(d.items ?? []).map((item) => (
                <li key={item.line_id}>
                  {item.quantity}× {item.name} · {money(item.value_minor, d.currency)}
                </li>
              ))}
            </ul>
          )}
          {d.claimed_minor != null && (
            <p className="text-sm font-medium">{t("help.claimed", { amount: money(d.claimed_minor, d.currency) })}</p>
          )}
        </Card>
      )}

      {(d.photos ?? []).length > 0 && (
        <Card title={t("ops.disputePhotos")}>
          <DisputePhotos disputeId={d.id} photos={d.photos ?? []} t={t} locale={locale} />
        </Card>
      )}

      {d.auto_decision && (
        <Card title={t("help.automatic")}>
          <p className="text-sm">
            {d.auto_resolved_at
              ? t("help.settledAutomatically", { when: shortDateTime(d.auto_resolved_at, locale) })
              : t("help.notSettled", { why: d.auto_decision.stopped_by ? t(`help.check.${d.auto_decision.stopped_by}` as MessageKey) : "—" })}
          </p>
          <ul className="mt-2 text-xs">
            {(d.auto_decision.checks ?? []).map((c, i) => (
              <li key={i}>
                {c.passed ? "✓" : "✗"} {t(`help.check.${c.check}` as MessageKey)}
              </li>
            ))}
          </ul>
        </Card>
      )}

      {proofs.length > 0 && (
        <Card title={t("proof.title")}>
          {proofs.map((p) => (
            <DeliveryProof key={p.id} deliveryId={p.id} proof={p.proof} t={t} locale={locale} />
          ))}
        </Card>
      )}

      {d.resolution_code && (
        <Card title={t("ops.resolution")}>
          <p className="text-sm">
            {t(`ops.resolutionCode.${d.resolution_code as "refund_customer" | "credit_restaurant" | "no_action"}`)}
            {d.resolution_amount_minor !== null && ` · ${money(d.resolution_amount_minor, d.currency)}`}
          </p>
        </Card>
      )}

      <Card title={t("ops.trail")}>
        <Table
          head={
            <tr>
              <th className="py-2 pr-3">{t("ops.when")}</th>
              <th className="py-2 pr-3">{t("ops.what")}</th>
              <th className="py-2 pr-3">{t("ops.who")}</th>
              <th className="py-2 pr-3">{t("ops.note")}</th>
            </tr>
          }
        >
          {(d.events ?? []).map((e, i) => (
            <tr key={i}>
              <td className="py-2 pr-3">{shortDateTime(e.occurred_at, locale)}</td>
              <td className="py-2 pr-3">{e.action}{e.to_status ? ` → ${e.to_status}` : ""}</td>
              <td className="py-2 pr-3">{e.actor ?? e.actor_party}</td>
              <td className="py-2 pr-3">
                {e.note}
                {e.internal ? <span className="ml-2 text-xs text-black/65">({t("ops.internalNote")})</span> : null}
              </td>
            </tr>
          ))}
        </Table>
      </Card>

      {open && (
        <Card title={t("ops.decide")}>
          <ActionForm action={moveDispute} submitLabel={t("common.save")}>
            <input type="hidden" name="dispute" value={d.id} />
            <Choice
              label={t("ops.status")}
              name="status"
              options={[
                ...(d.status === "open" ? [{ value: "investigating", label: t("ops.disputeStatus.investigating") }] : []),
                { value: "resolved", label: t("ops.disputeStatus.resolved") },
                { value: "rejected", label: t("ops.disputeStatus.rejected") },
              ]}
            />
            <Choice
              label={t("ops.resolution")}
              name="resolution_code"
              options={(["refund_customer", "credit_restaurant", "no_action"] as const).map((c) => ({ value: c, label: t(`ops.resolutionCode.${c}`) }))}
            />
            <Field label={t("ops.amount", { currency: d.currency })} name="amount" placeholder="0.00" />
            <Field label={t("ops.note")} name="note" />
          </ActionForm>
          <p className="mt-2 text-xs text-black/65">{t("ops.resolveNote")}</p>
          <div className="mt-4">
            <ActionForm action={commentOnDispute} submitLabel={t("ops.addNote")} tone="quiet">
              <input type="hidden" name="dispute" value={d.id} />
              <Field label={t("ops.note")} name="note" required className="min-w-64" />
              <label className="flex items-center gap-1 text-xs">
                <input type="checkbox" name="visible_to_restaurant" /> {t("ops.noteVisibleToRestaurant")}
              </label>
            </ActionForm>
          </div>
        </Card>
      )}
    </>
  );
}
