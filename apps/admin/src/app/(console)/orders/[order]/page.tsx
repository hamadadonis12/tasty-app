import Link from "next/link";
import { codeLabel, reasonLabel } from "@/lib/labels";

import { Card, Pill, Table } from "@/components/ui";
import { DecisionForm } from "@/components/decision-form";
import { CallLog } from "@/components/call-log";
import { DeliveryProof } from "@/components/delivery-proof";
import { releaseHold } from "@/lib/decision-actions";
import { LoadFailure } from "@/components/load-failure";
import { RevealPhone } from "@/components/reveal-phone";
import { ApiError, api, money, shortDateTime } from "@/lib/api";
import type { AdminOrderDetail } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";
import { mayRevealPhone } from "@/lib/contact";
import { currentUser } from "@/lib/session";
import { PageHeader, SummaryCard } from "@/components/page";
import { Tabs } from "@/components/tabs";
import { CancelOrderPanel } from "@/components/cancel-order";

export const dynamic = "force-dynamic";

/** Statuses an order can still be cancelled from (the API checks again). */
const CANCELLABLE = new Set(["scheduled", "placed", "accepted", "preparing", "ready", "dispatched", "picked_up"]);

/** One order: what was in it, where it stands, who moved it and why (NF-135). */
export default async function OrderPage({ params }: { params: Promise<{ order: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const { order: id } = await params;

  let order: AdminOrderDetail;

  try {
    order = await api<AdminOrderDetail>(`/admin/orders/${encodeURIComponent(id)}`);
  } catch (error) {
    return (
      <>
        <PageHeader title={t("orders.thisOrder")} breadcrumbs={[{ label: t("orders.title"), href: "/orders" }]} />
        <LoadFailure
        what={t("orders.thisOrder")}
        detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")}
      />
      </>
    );
  }

  const cur = order.currency;
  // The customer's number comes masked; "Show number" for those allowed (audited).
  const reveal = mayRevealPhone((await currentUser())?.permissions ?? null);

  return (
    <>
      <PageHeader
        title={order.reference}
        breadcrumbs={[{ label: t("orders.title"), href: "/orders" }]}
        badges={
          <>
            <Pill tone={order.status === "cancelled" ? "bad" : order.status === "delivered" ? "good" : "info"}>{order.status_label}</Pill>
            {order.on_risk_hold && <Pill tone="warn">{t("risk.title")}</Pill>}
          </>
        }
        description={order.fulfilment === "pickup" ? t("ops.pickupOrder") : undefined}
      />

      <SummaryCard
        items={[
          { label: t("src_c_promotion_create.restaurant"), value: order.restaurant, hint: order.branch ?? undefined },
          { label: t("orders.customer"), value: order.customer?.name, hint: order.delivery_area || undefined },
          { label: t("src_deliveries_page.total"), value: money(order.total_centimes, cur), hint: t(`payment.${order.payment_state}` as Parameters<typeof t>[0]) },
          { label: t("orders.placed"), value: shortDateTime(order.placed_at, locale), hint: order.delivered_at ? `${t("src_deliveries_delivery_page.delivered")} ${shortDateTime(order.delivered_at, locale)}` : undefined },
        ]}
      />

      {/* Cancel and refund, while the order can still be stopped (portal redesign, Dec 2026). */}
      {CANCELLABLE.has(order.status) && (
        <CancelOrderPanel orderId={order.id} total={order.total_centimes} currency={cur} paid={order.paid_at !== null} hasDriver={order.deliveries.some((d) => d.driver !== null && !["delivered", "cancelled", "reassigned"].includes(d.stage))} />
      )}

      {/* Waiting for a risk review before dispatch (audit G-118). */}
      {(order.on_risk_hold || order.risk_flags.length > 0) && (
        <Card title={t("risk.title")}>
          <ul className="space-y-1 text-sm">
            {order.risk_flags.map((flag) => (
              <li key={flag.id}>
                <Pill tone="warn">{codeLabel(t, "risk.rule", flag.rule)}</Pill>
              </li>
            ))}
          </ul>
          {order.on_risk_hold && (
            <div className="mt-3">
              <p className="mb-2 text-sm">{t("risk.heldExplain")}</p>
              <DecisionForm action={releaseHold} label={t("risk.release")} confirm className="flex flex-wrap items-end gap-2">
                <input type="hidden" name="order" value={order.id} />
                <input name="note" placeholder={t("risk.note")} className="rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm" />
              </DecisionForm>
            </div>
          )}
          <Link href="/risk" className="mt-2 block text-sm underline">
            {t("risk.allFlags")}
          </Link>
        </Card>
      )}

      {/* A delivery the driver could not hand over (audit G-131). */}
      {order.delivery_failures.length > 0 && (
        <Card title={t("failures.title")}>
          <ul className="space-y-2 text-sm">
            {order.delivery_failures.map((f) => (
              <li key={f.id}>
                <Pill tone={f.status === "open" ? "warn" : "neutral"}>{codeLabel(t, "failures.reason", f.reason)}</Pill>{" "}
                {f.driver ?? "—"} · {shortDateTime(f.reported_at, locale)} · {codeLabel(t, "failures.status", f.status)}
                {f.note && <span className="block italic text-black/70">“{f.note}”</span>}
              </li>
            ))}
          </ul>
          <Link href="/delivery-failures" className="mt-2 block text-sm underline">
            {t("failures.all")}
          </Link>
        </Card>
      )}

      <Tabs
        label={t("page.tabs")}
        items={[
          {
            id: "details",
            label: t("orders.summary"),
            content: (
              <div className="grid gap-4 md:grid-cols-2 [&>*]:min-w-0">
                <Card title={t("orders.summary")}>
                  <dl className="space-y-2 text-sm">
                    <Row label={t("src_c_promotion_create.restaurant")} value={`${order.restaurant ?? "—"} · ${order.branch ?? "—"}`} />
                    <Row label={t("orders.customer")} value={order.customer?.name ?? "—"} />
                    {order.customer && (
                      <Row
                        label={t("customers.phone")}
                        value={<RevealPhone masked={order.customer.phone} target="order" id={order.id} allowed={reveal} />}
                      />
                    )}
                    <Row label={t("orders.area")} value={order.delivery_area || "—"} />
                    <Row label={t("orders.payment")} value={t(`payment.${order.payment_state}` as Parameters<typeof t>[0])} />
                    <Row label={t("orders.placed")} value={shortDateTime(order.placed_at, locale)} />
                    {order.scheduled_for && <Row label={t("orders.scheduledFor")} value={shortDateTime(order.scheduled_for, locale)} />}
                    {order.released_at && <Row label={t("orders.releasedAt")} value={shortDateTime(order.released_at, locale)} />}
                    {order.leave_at_door && <Row label={t("orders.leaveAtDoor")} value="✓" />}
                    <Row label={t("src_deliveries_delivery_page.delivered")} value={shortDateTime(order.delivered_at, locale)} />
                    {order.cash_collected_centimes !== null && (
                      <Row label={t("orders.cashCollected")} value={money(order.cash_collected_centimes, cur)} />
                    )}
                    {order.cancelled_at && (
                      <>
                        <Row label={t("orders.cancelled")} value={shortDateTime(order.cancelled_at, locale)} />
                        <Row label={t("orders.reason")} value={order.cancellation_reason ?? "—"} />
                        {order.cancellation_message && <Row label={t("orders.customerTold")} value={order.cancellation_message} />}
                      </>
                    )}
                  </dl>
                </Card>

                <Card title={t("orders.items")}>
                  <ul className="divide-y divide-black/10 text-sm">
                    {order.items.map((item, i) => (
                      <li key={i} className="flex justify-between gap-3 py-2">
                        <div>
                          <p className="font-medium">
                            {item.quantity} × {item.name}
                          </p>
                          {item.modifiers.length > 0 && (
                            <p className="text-xs text-black/60">{item.modifiers.map((m) => m.name).join(", ")}</p>
                          )}
                          {item.notes && <p className="text-xs text-black/60">“{item.notes}”</p>}
                        </div>
                        <span className="tabular-nums">{money(item.line_total_centimes, cur)}</span>
                      </li>
                    ))}
                  </ul>
                  <dl className="mt-3 space-y-1 border-t border-black/10 pt-3 text-sm">
                    <Row label={t("orders.subtotal")} value={money(order.subtotal_centimes, cur)} />
                    <Row label={t("orders.deliveryFee")} value={money(order.delivery_fee_centimes, cur)} />
                    {(order.busy_fee_centimes ?? 0) > 0 && (
                      <Row
                        label={t("ops.busyFee", { share: money(order.busy_fee_driver_share_centimes ?? 0, cur) })}
                        value={money(order.busy_fee_centimes ?? 0, cur)}
                      />
                    )}
                    {order.small_order_fee_centimes > 0 && (
                      <Row label={t("ops.smallOrderFee")} value={money(order.small_order_fee_centimes, cur)} />
                    )}
                    {order.tax.tax_centimes > 0 && (
                      <Row
                        label={order.tax.inclusive ? t("ops.taxIncluded", { label: order.tax.label ?? t("ops.tax") }) : (order.tax.label ?? t("ops.tax"))}
                        value={money(order.tax.tax_centimes, cur)}
                      />
                    )}
                    {order.adjustments.map((a) => (
                      <Row
                        key={a.id}
                        label={`${t("ops.takenOff", { quantity: a.quantity, item: a.item })}${a.refund_status === "due" ? ` · ${t("ops.refundDue")}` : ""}`}
                        value={`−${money(a.amount_centimes, cur)}`}
                      />
                    ))}
                    <Row label={t("src_deliveries_page.total")} value={money(order.total_centimes, cur)} />
                    {(order.tip_centimes ?? 0) > 0 && (
                      // All the driver's; never in the total or the restaurant's figures (#54).
                      <Row
                        label={`${t("orders.driverTip")}${order.tip_source ? ` · ${t(`orders.tipSource.${order.tip_source}`)}` : ""}`}
                        value={money(order.tip_centimes ?? 0, cur)}
                      />
                    )}
                  </dl>
                </Card>
              </div>
            ),
          },
          {
            id: "history",
            label: t("orders.history"),
            count: order.events.length,
            content: (
              <Card title={t("orders.history")}>
                <Table
                  head={
                    <tr>
                      <th className="py-2 pr-3">{t("orders.when")}</th>
                      <th className="py-2 pr-3">{t("orders.change")}</th>
                      <th className="py-2 pr-3">{t("orders.by")}</th>
                      <th className="py-2 pr-3">{t("orders.reason")}</th>
                    </tr>
                  }
                >
                  {order.events.map((e, i) => (
                    <tr key={i} className="align-top">
                      <td className="py-2 pr-3 text-black/60">{shortDateTime(e.occurred_at, locale)}</td>
                      <td className="py-2 pr-3">
                        {e.from ? `${codeLabel(t, "orderStatus", e.from)} → ` : ""}
                        {codeLabel(t, "orderStatus", e.to)}
                      </td>
                      <td className="py-2 pr-3">{e.by_name ?? codeLabel(t, "actor", e.by)}</td>
                      {/* Codes the system writes in words (staging report, P12). */}
                      <td className="py-2 pr-3">{reasonLabel(t, "historyReason", e.reason)}</td>
                    </tr>
                  ))}
                </Table>
              </Card>
            ),
          },
          ...(order.deliveries.length > 0
            ? [
                {
                  id: "deliveries",
                  label: t("src_layout.deliveries"),
                  count: order.deliveries.length,
                  content: (
                    <>
                      {order.deliveries.length > 0 && (
                        <Card title={t("src_layout.deliveries")}>
                          <ul className="space-y-2 text-sm">
                            {order.deliveries.map((d) => (
                              <li key={d.id} className="space-y-2">
                                <div className="flex items-center justify-between gap-3">
                                  <Link href={`/deliveries/${d.id}`} className="underline">
                                    {d.driver ?? t("src_deliveries_page.not_assigned")}
                                  </Link>
                                  <Pill>{d.stage_label}</Pill>
                                </div>
                                {d.proof && <DeliveryProof deliveryId={d.id} proof={d.proof} t={t} locale={locale} />}
                              </li>
                            ))}
                          </ul>
                        </Card>
                      )}
                    </>
                  ),
                },
              ]
            : []),
          ...(order.fulfilment !== "pickup"
            ? [
                {
                  id: "contact",
                  label: t("orders.contactTab"),
                  content: (
                    <>
                      {/* In-app calls between the customer and the driver: who, when, how long; never a recording. */}
                      <CallLog orderId={order.id} t={t} locale={locale} />
                      <Card title={t("chat.title")}>
                        <form method="get" action={`/orders/${order.id}/chat`} className="flex flex-wrap items-end gap-2 text-sm">
                          <label className="flex flex-col text-xs">
                            <span className="text-black/65">{t("chat.reason")}</span>
                            <input name="reason" required maxLength={255} className="min-w-64 rounded-lg border border-black/20 px-2 py-1 text-sm" />
                          </label>
                          <button type="submit" className="rounded-lg border border-black/20 bg-surface px-3 py-1.5 text-xs font-semibold">
                            {t("chat.open")}
                          </button>
                        </form>
                        <p className="mt-2 text-xs text-black/65">{t("chat.audited")}</p>
                      </Card>
                    </>
                  ),
                },
              ]
            : []),
        ]}
      />
    </>
  );
}

function Row({ label, value }: { label: string; value: React.ReactNode }) {
  return (
    <div className="flex justify-between gap-4">
      <dt className="text-black/65">{label}</dt>
      <dd className="text-right font-medium">{value}</dd>
    </div>
  );
}
