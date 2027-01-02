import { Tabs } from "@/components/tabs";
import { codeLabel } from "@/lib/labels";
import { currencyName } from "@/lib/format";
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
import type {
  AdminOrderDetail,
  DeliveryProof as DeliveryProofData,
} from "@/lib/types";
import { ActionLink, PageHeader } from "@/components/page";

export const dynamic = "force-dynamic";

const TONE = {
  open: "warn",
  investigating: "info",
  resolved: "good",
  rejected: "neutral",
} as const;

/**
 * One dispute: what was claimed, its full trail, and the resolution
 * (audit G-123). A refund or credit becomes an adjustment on the
 * restaurant's next statement; nothing is paid from here.
 */
export default async function DisputePage({
  params,
}: {
  params: Promise<{ dispute: string }>;
}) {
  const { dispute: id } = await params;
  const t = await getT();
  const locale = await getLocale();
  let d: Dispute;

  try {
    d = await api<Dispute>(`/admin/disputes/${id}`);
  } catch (error) {
    return (
      <LoadFailure
        what={t("ops.disputes")}
        detail={
          error instanceof ApiError
            ? error.message
            : t("src_page.unknown_error")
        }
      />
    );
  }

  const open = d.status === "open" || d.status === "investigating";

  /*
   * The driver's photo of the hand-over (feature #41), read from the order:
   * "it never arrived" is the question it answers. A reviewer without access
   * to orders simply does not see it.
   */
  let proofs: { id: string; proof: DeliveryProofData | null | undefined }[] =
    [];
  // When the driver entered the customer's handover code (QA D7).
  let codeConfirmedAt: string | null = null;
  if (d.order_id) {
    try {
      const order = await api<AdminOrderDetail>(
        `/admin/orders/${encodeURIComponent(d.order_id)}`,
      );
      proofs = order.deliveries
        .filter((x) => x.proof)
        .map((x) => ({ id: x.id, proof: x.proof }));
      codeConfirmedAt =
        order.deliveries.find((x) => x.code_confirmed_at)?.code_confirmed_at ??
        null;
    } catch {
      proofs = [];
    }
  }

  const others = d.other_disputes ?? [];
  const cashPayer = d.payment_method === "cash";

  return (
    <>
      <PageHeader
        title={t("ops.disputeOn", { reference: d.order_reference ?? "" })}
        breadcrumbs={[{ label: t("ops.disputes"), href: "/disputes" }]}
        badges={
          <>
            <Pill tone={TONE[d.status]}>
              {t(`ops.disputeStatus.${d.status}`)}
            </Pill>
            {/* The same party complained about this order before (QA D7). */}
            {d.repeat_complaint && (
              <Pill tone="bad">{t("ops.repeatComplaint")}</Pill>
            )}
          </>
        }
        description={
          <>
            {d.restaurant} ·{" "}
            {t(
              d.opened_by_party === "customer"
                ? "ops.customer"
                : "ops.restaurant",
            )}{" "}
            · {d.reason}
          </>
        }
        actions={
          d.order_id ? (
            <ActionLink href={`/orders/${d.order_id}`}>
              {t("ops.openOrder")}
            </ActionLink>
          ) : undefined
        }
      />
      {d.description && (
        <blockquote className="border-l-4 border-black/10 pl-3 text-sm">
          {d.description}
        </blockquote>
      )}

      {/* The support case opened with a customer's report, and when it is due an answer (plan S2). */}
      {d.case && (
        <p className="flex flex-wrap items-center gap-2 text-sm">
          <span className="font-medium">
            {t("ops.disputeCase", { reference: d.case.reference })}
          </span>
          {d.case.first_response_at ? (
            <span className="text-black/70">
              {t("ops.disputeAnswered", {
                when: shortDateTime(d.case.first_response_at, locale),
              })}
            </span>
          ) : d.case.respond_by ? (
            <span className="text-black/70">
              {t("ops.disputeReplyBy", {
                when: shortDateTime(d.case.respond_by, locale),
              })}
            </span>
          ) : null}
          {d.case.response_breached && (
            <Pill tone="bad">{t("ops.disputeReplyOverdue")}</Pill>
          )}
        </p>
      )}

      {((d.items ?? []).length > 0 || d.claimed_minor != null) && (
        <Card title={t("help.whatWasReported")}>
          {(d.items ?? []).length > 0 && (
            <ul className="mb-2 text-sm">
              {(d.items ?? []).map((item) => (
                <li key={item.line_id}>
                  {item.quantity}× {item.name} ·{" "}
                  {money(item.value_minor, d.currency)}
                </li>
              ))}
            </ul>
          )}
          {d.claimed_minor != null && (
            <p className="text-sm font-medium">
              {t("help.claimed", {
                amount: money(d.claimed_minor, d.currency),
              })}
            </p>
          )}
        </Card>
      )}

      {(d.photos ?? []).length > 0 && (
        <Card title={t("ops.disputePhotos")}>
          <DisputePhotos
            disputeId={d.id}
            photos={d.photos ?? []}
            t={t}
            locale={locale}
          />
        </Card>
      )}

      {d.auto_decision && (
        <Card title={t("help.automatic")}>
          <p className="text-sm">
            {d.auto_resolved_at
              ? t("help.settledAutomatically", {
                  when: shortDateTime(d.auto_resolved_at, locale),
                })
              : t("help.notSettled", {
                  why: d.auto_decision.stopped_by
                    ? t(
                        `help.check.${d.auto_decision.stopped_by}` as MessageKey,
                      )
                    : "—",
                })}
          </p>
          <ul className="mt-2 text-xs">
            {(d.auto_decision.checks ?? []).map((c, i) => (
              <li key={i}>
                {c.passed ? "✓" : "✗"}{" "}
                {t(`help.check.${c.check}` as MessageKey)}
              </li>
            ))}
          </ul>
        </Card>
      )}

      {(proofs.length > 0 || codeConfirmedAt) && (
        <Card title={t("proof.title")}>
          {codeConfirmedAt && (
            <p className="mb-2 text-sm font-medium" data-testid="handover-code">
              {t("ops.handoverCodeConfirmed", {
                when: shortDateTime(codeConfirmedAt, locale),
              })}
            </p>
          )}
          {proofs.map((p) => (
            <DeliveryProof
              key={p.id}
              deliveryId={p.id}
              proof={p.proof}
              t={t}
              locale={locale}
            />
          ))}
        </Card>
      )}

      {/* Everything else reported on this order, and the money already given back (QA D1, D7). */}
      <Card title={t("ops.onThisOrder")}>
        {d.given_back_minor !== undefined && (
          <p className="text-sm" data-testid="given-back">
            {t("ops.givenBack", {
              given: money(d.given_back_minor, d.currency),
              total: money(d.order_total_minor ?? 0, d.currency),
              left: money(d.refundable_minor ?? 0, d.currency),
            })}
          </p>
        )}
        {others.length === 0 ? (
          <p className="mt-1 text-sm text-black/65">
            {t("ops.noOtherDisputes")}
          </p>
        ) : (
          <ul className="mt-2 space-y-1 text-sm" data-testid="other-disputes">
            {others.map((o) => (
              <li key={o.id}>
                <a className="underline" href={`/disputes/${o.id}`}>
                  {o.reason ?? o.reason_code}
                </a>
                {" · "}
                {t(
                  o.opened_by_party === "customer"
                    ? "ops.customer"
                    : "ops.restaurant",
                )}
                {o.created_at
                  ? ` · ${shortDateTime(o.created_at, locale)}`
                  : ""}
                {" · "}
                {t(`ops.disputeStatus.${o.status}`)}
                {o.resolution_amount_minor !== null &&
                  o.resolution_amount_minor > 0 &&
                  ` · ${money(o.resolution_amount_minor, d.currency)}`}
                {o.settled_automatically &&
                  ` (${t("ops.settledAutomatically")})`}
                {o.description && (
                  <span className="block text-xs text-black/65">
                    {o.description}
                  </span>
                )}
              </li>
            ))}
          </ul>
        )}
      </Card>

      {d.resolution_code && (
        <Card title={t("ops.resolution")}>
          <p className="text-sm">
            {t(
              `ops.resolutionCode.${d.resolution_code as "refund_customer" | "credit_restaurant" | "no_action"}`,
            )}
            {d.resolution_amount_minor !== null &&
              ` · ${money(d.resolution_amount_minor, d.currency)}`}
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
              <td className="py-2 pr-3">
                {shortDateTime(e.occurred_at, locale)}
              </td>
              <td className="py-2 pr-3">
                {codeLabel(t, "disputeEvent", e.action)}
                {e.to_status
                  ? ` → ${codeLabel(t, "ops.disputeStatus", e.to_status)}`
                  : ""}
              </td>
              <td className="py-2 pr-3">{e.actor ?? e.actor_party}</td>
              <td className="py-2 pr-3">
                {e.note}
                {e.internal ? (
                  <span className="ml-2 text-xs text-black/65">
                    ({t("ops.internalNote")})
                  </span>
                ) : null}
              </td>
            </tr>
          ))}
        </Table>
      </Card>

      {open && (
        <Card title={t("ops.decide")}>
          <Tabs
            label={t("ops.decide")}
            items={[
              {
                id: "decide",
                label: t("ops.decide"),
                content: (
                  <>
                    <ActionForm
                      action={moveDispute}
                      submitLabel={t("ops.saveDecision")}
                      className="grid gap-3 pt-3 text-sm sm:grid-cols-2"
                    >
                      <input type="hidden" name="dispute" value={d.id} />
                      <Choice
                        label={t("ops.status")}
                        name="status"
                        options={[
                          ...(d.status === "open"
                            ? [
                                {
                                  value: "investigating",
                                  label: t("ops.disputeStatus.investigating"),
                                },
                              ]
                            : []),
                          {
                            value: "resolved",
                            label: t("ops.disputeStatus.resolved"),
                          },
                          {
                            value: "rejected",
                            label: t("ops.disputeStatus.rejected"),
                          },
                        ]}
                      />
                      <Choice
                        label={t("ops.resolution")}
                        name="resolution_code"
                        options={(
                          [
                            "refund_customer",
                            "credit_restaurant",
                            "no_action",
                          ] as const
                        ).map((c) => ({
                          value: c,
                          label: t(`ops.resolutionCode.${c}`),
                        }))}
                      />
                      <Field
                        label={t("ops.amount", {
                          currency: currencyName(d.currency),
                        })}
                        name="amount"
                        placeholder="0"
                      />
                      <Field label={t("ops.note")} name="note" />
                    </ActionForm>
                    <p className="mt-2 text-xs text-black/65">
                      {t("ops.resolveNote")}
                    </p>
                    {d.refundable_minor !== undefined && (
                      <p className="mt-1 text-xs text-black/65">
                        {t("ops.refundAtMost", {
                          amount: money(d.refundable_minor, d.currency),
                        })}
                      </p>
                    )}
                    <p className="mt-1 text-xs text-black/65">
                      {t("ops.rejectNote")}
                    </p>
                    {/* A cash payer has no account to refund: support sends it (QA D8). */}
                    {cashPayer && (
                      <p className="mt-1 text-xs font-medium">
                        {t("ops.cashRefundNote")}
                      </p>
                    )}
                  </>
                ),
              },
              {
                id: "note",
                label: t("ops.tabNote"),
                content: (
                  <ActionForm
                    action={commentOnDispute}
                    submitLabel={t("ops.addNote")}
                    tone="quiet"
                    className="grid gap-3 pt-3 text-sm"
                  >
                    <input type="hidden" name="dispute" value={d.id} />
                    <Field
                      label={t("ops.note")}
                      name="note"
                      required
                      className="w-full"
                    />
                    <label className="flex items-center gap-1 text-xs">
                      <input type="checkbox" name="visible_to_restaurant" />{" "}
                      {t("ops.noteVisibleToRestaurant")}
                    </label>
                  </ActionForm>
                ),
              },
            ]}
          />
        </Card>
      )}
    </>
  );
}
