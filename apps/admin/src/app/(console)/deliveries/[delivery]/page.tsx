import Link from "next/link";
import { codeLabel, reasonLabel } from "@/lib/labels";

import { DeliveryControls } from "@/components/delivery-controls";
import { DeliveryProof } from "@/components/delivery-proof";
import { Card, Pill, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api, money, shortDateTime } from "@/lib/api";
import { canIntervene } from "@/lib/rules";
import type { Delivery } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";
import { PageHeader, SummaryCard } from "@/components/page";
import { Tabs } from "@/components/tabs";

export const dynamic = "force-dynamic";

export default async function DeliveryPage({
  params,
}: {
  params: Promise<{ delivery: string }>;
}) {
  const t = await getT();
  const locale = await getLocale();
  const { delivery: id } = await params;

  let delivery: Delivery;

  try {
    delivery = await api<Delivery>(`/admin/deliveries/${id}`);
  } catch (error) {
    return (
      <LoadFailure
        what={t("src_deliveries_delivery_page.this_delivery")}
        detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")}
      />
    );
  }

  const finished = !canIntervene(delivery.stage);

  return (
    <>
      <PageHeader
        title={delivery.order_reference ?? delivery.id.slice(0, 8)}
        breadcrumbs={[{ label: t("src_layout.deliveries"), href: "/deliveries" }]}
        badges={
          <>
            <Pill tone={finished ? "neutral" : "info"}>{delivery.stage_label}</Pill>
            {delivery.help_requested_at && <Pill tone="bad">{t("delivery.needsHelp")}</Pill>}
            {delivery.escalated_at && <Pill tone="bad">{t("delivery.escalated")}</Pill>}
            {delivery.completed_by_operations && <Pill tone="neutral">{t("delivery.completedByOperations")}</Pill>}
          </>
        }
      />

      <SummaryCard
        items={[
          { label: t("src_c_promotion_create.restaurant"), value: delivery.restaurant, hint: delivery.branch ?? undefined },
          { label: t("src_drivers_page.driver"), value: delivery.driver?.name ?? t("src_deliveries_page.not_assigned"), hint: delivery.driver?.vehicle ?? undefined },
          { label: t("src_deliveries_delivery_page.dropoff_eta"), value: shortDateTime(delivery.dropoff_eta_at, locale) },
          { label: t("src_deliveries_page.payout"), value: money(delivery.payout_centimes) },
        ]}
      />

      {delivery.help_requested_at && (
        <Card title={t("delivery.needsHelp")}>
          <p className="text-sm font-medium text-red-800">
            {t("delivery.helpAsked", { when: shortDateTime(delivery.help_requested_at, locale) })}
            {delivery.help_reason ? ` — ${delivery.help_reason}` : ""}
          </p>
        </Card>
      )}

      {delivery.escalated_at && (
        <Card title={t("delivery.escalated")}>
          <p className="text-sm font-medium text-red-800">
            {t(`delivery.escalation_${delivery.escalation_reason ?? "stuck"}` as MessageKey, {
              when: shortDateTime(delivery.escalated_at, locale),
            })}
          </p>
        </Card>
      )}

      {delivery.handover?.locked && (
        <Card title={t("delivery.handoverTitle")}>
          <p className="text-sm font-medium text-red-800">{t("delivery.handoverLocked")}</p>
        </Card>
      )}

      <Tabs
        label={t("page.tabs")}
        items={[
          {
            id: "details",
            label: t("src_deliveries_delivery_page.delivery"),
            content: (
              <>
                <div className="grid gap-4 md:grid-cols-2 [&>*]:min-w-0">
                  <Card title={t("src_deliveries_delivery_page.delivery")}>
                    <dl className="space-y-2 text-sm">
                      <Row label={t("src_c_promotion_create.restaurant")} value={`${delivery.restaurant ?? "—"} · ${delivery.branch ?? "—"}`} />
                      <Row label={t("src_drivers_page.driver")} value={delivery.driver?.name ?? t("src_deliveries_page.not_assigned")} />
                      <Row label={t("src_drivers_page.vehicle")} value={delivery.driver?.vehicle ?? "—"} />
                      <Row label={t("src_deliveries_page.payout")} value={money(delivery.payout_centimes)} />
                      <Row label={t("src_deliveries_delivery_page.assigned")} value={shortDateTime(delivery.assigned_at, locale)} />
                      <Row label={t("src_deliveries_delivery_page.delivered")} value={shortDateTime(delivery.delivered_at, locale)} />
                      {delivery.cancellation_reason && (
                        <Row label={t("src_deliveries_delivery_page.cancelled_because")} value={delivery.cancellation_reason} />
                      )}
                    </dl>

                    {/* Carried with other orders by the same driver (G-124). */}
                    {delivery.group && delivery.group.deliveries.length > 0 && (
                      <div className="mt-4 text-sm">
                        <p className="font-medium">{t("delivery.carriedWith")}</p>
                        <ul className="mt-1 space-y-1">
                          {delivery.group.deliveries.map((other) => (
                            <li key={other.id}>
                              <Link href={`/deliveries/${other.id}`} className="underline">
                                {other.order_reference ?? other.id.slice(0, 8)}
                              </Link>
                            </li>
                          ))}
                        </ul>
                      </div>
                    )}

                    <p className="mt-4 text-xs text-black/65">
                      {t("src_deliveries_delivery_page.the_customer_apos_s_address_and_the_hand")}
                    </p>
                  </Card>

                  <Card title={t("src_deliveries_delivery_page.dispatch_geography")}>
                    <dl className="space-y-2 text-sm">
                      <Row label={t("src_deliveries_delivery_page.restaurant_cell")} value={delivery.branch_h3 ?? "—"} />
                      <Row label={t("src_deliveries_delivery_page.customer_cell")} value={delivery.customer_h3 ?? "—"} />
                      <Row label={t("src_deliveries_delivery_page.pickup_eta")} value={shortDateTime(delivery.pickup_eta_at, locale)} />
                      <Row label={t("src_deliveries_delivery_page.dropoff_eta")} value={shortDateTime(delivery.dropoff_eta_at, locale)} />
                    </dl>

                    <p className="mt-4 text-xs text-black/65">
                      {t("src_deliveries_delivery_page.cells_are_h3_hexagons_which_is_how_dispa")}
                    </p>
                  </Card>
                </div>
              </>
            ),
          },
          {
            id: "history",
            label: t("src_deliveries_delivery_page.what_happened"),
            count: delivery.events.length,
            content: (
              <>
                <Card title={t("src_deliveries_delivery_page.what_happened")}>
                  {delivery.events.length === 0 ? (
                    <p className="text-sm text-black/60">{t("src_deliveries_delivery_page.no_stage_changes_recorded_yet")}</p>
                  ) : (
                    <Table
                      head={
                        <tr>
                          <th className="py-2 pr-3">{t("src_audit_page.when")}</th>
                          <th className="py-2 pr-3">{t("src_promotions_page.change")}</th>
                          <th className="py-2 pr-3">{t("src_deliveries_delivery_page.by")}</th>
                          <th className="py-2 pr-3">{t("src_c_delivery_controls.reason")}</th>
                        </tr>
                      }
                    >
                      {delivery.events.map((event, index) => (
                        <tr key={`${event.occurred_at}-${index}`}>
                          <td className="py-2 pr-3 whitespace-nowrap text-black/60">
                            {shortDateTime(event.occurred_at, locale)}
                          </td>
                          <td className="py-2 pr-3">
                            {codeLabel(t, "stage", event.from)} → <span className="font-medium">{codeLabel(t, "stage", event.to)}</span>
                          </td>
                          <td className="py-2 pr-3">{codeLabel(t, "actor", event.actor_type)}</td>
                          <td className="py-2 pr-3 text-black/70">{reasonLabel(t, "historyReason", event.reason)}</td>
                        </tr>
                      ))}
                    </Table>
                  )}
                </Card>
              </>
            ),
          },
          {
            id: "dispatch",
            label: t("delivery.offersTitle"),
            count: (delivery.offers ?? []).length,
            content: (
              <>
                <Card title={t("delivery.offersTitle")}>
                  {(delivery.offers ?? []).length === 0 ? (
                    <p className="text-sm text-black/60">{t("delivery.noOffers")}</p>
                  ) : (
                    <Table
                      head={
                        <tr>
                          <th className="py-2 pr-3">{t("src_drivers_page.driver")}</th>
                          <th className="py-2 pr-3">{t("delivery.answer")}</th>
                          <th className="py-2 pr-3">{t("delivery.asked")}</th>
                          <th className="py-2 pr-3">{t("delivery.answered")}</th>
                        </tr>
                      }
                    >
                      {(delivery.offers ?? []).map((offer) => (
                        <tr key={offer.id}>
                          <td className="py-2 pr-3">{offer.driver}</td>
                          <td className="py-2 pr-3">
                            <Pill tone={offer.status === "accepted" ? "good" : offer.status === "offered" ? "info" : "neutral"}>
                              {codeLabel(t, "offerStatus", offer.status)}
                            </Pill>
                          </td>
                          <td className="py-2 pr-3 text-black/60">{shortDateTime(offer.offered_at, locale)}</td>
                          <td className="py-2 pr-3 text-black/60">{shortDateTime(offer.responded_at, locale)}</td>
                        </tr>
                      ))}
                    </Table>
                  )}
                </Card>

                {(delivery.dispatch_attempts ?? []).length > 0 && (
                  <Card title={t("delivery.searchesTitle")}>
                    <ul className="space-y-3 text-sm">
                      {(delivery.dispatch_attempts ?? []).map((attempt, index) => (
                        <li key={`${attempt.occurred_at}-${index}`}>
                          <p>
                            <span className="text-black/60">{shortDateTime(attempt.occurred_at, locale)}</span> ·{" "}
                            {attempt.candidates_found > 0
                              ? t("delivery.searchFound", { count: attempt.candidates_found })
                              : t("delivery.searchNobody")}
                          </p>
                          {attempt.rejections.length > 0 && (
                            <ul className="mt-1 list-inside list-disc text-black/70">
                              {attempt.rejections.map((r, i) => (
                                <li key={i}>
                                  {r.driver}: {t(`skipReason.${r.reason}` as Parameters<typeof t>[0])}
                                </li>
                              ))}
                            </ul>
                          )}
                        </li>
                      ))}
                    </ul>
                  </Card>
                )}
              </>
            ),
          },
          {
            id: "proof",
            label: t("proof.title"),
            content: (
              <>
                <Card title={t("proof.title")}>
                  <DeliveryProof deliveryId={delivery.id} proof={delivery.proof} t={t} locale={locale} />
                </Card>
              </>
            ),
          },
          {
            id: "actions",
            label: t("src_deliveries_delivery_page.intervene"),
            content: (
              <>
                {finished ? (
                  <Card title={t("src_deliveries_delivery_page.intervene")}>
                    <p className="text-sm text-black/60">
                      {t("src_deliveries_delivery_page.this_delivery_has_finished_there_is_noth")}
                    </p>
                  </Card>
                ) : (
                  <DeliveryControls
                    deliveryId={delivery.id}
                    handoverLocked={delivery.handover?.locked ?? false}
                    canMarkDelivered={delivery.can_mark_delivered ?? false}
                  />
                )}
              </>
            ),
          },
        ]}
      />
    </>
  );
}

function Row({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex justify-between gap-4">
      <dt className="text-black/65">{label}</dt>
      <dd className="text-right font-medium">{value}</dd>
    </div>
  );
}
