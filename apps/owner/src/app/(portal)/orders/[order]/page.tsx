import Link from "next/link";

import { ActionForm } from "@/components/action-form";
import { commentOnDispute, openDispute } from "@/lib/catalogue-actions";
import { RESTAURANT_DISPUTE_REASONS } from "@/lib/catalogue-types";
import { ApiError, api, money, shortDateTime } from "@/lib/api";
import { Card, ErrorPanel, Pill } from "@/components/ui";
import { StageActions } from "@/components/stage-actions";
import { AdjustOrder } from "@/components/adjust-order";
import { KitchenTicket } from "@/components/kitchen-ticket";
import { ticketQr } from "@/lib/ticket-qr";
import { AutoPrintToggle, PrintTicketButton } from "@/components/print-ticket";
import type { OrderDetail } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";

export const dynamic = "force-dynamic";

export default async function OrderPage({ params }: { params: Promise<{ order: string }> }) {
  const { order: orderId } = await params;
  const t = await getT();
  const locale = await getLocale();

  let order: OrderDetail;

  try {
    order = await api<OrderDetail>(`/owner/orders/${orderId}`);
  } catch (error) {
    return (
      <ErrorPanel
        title={t("order.loadFailed")}
        detail={error instanceof ApiError ? error.message : t("common.unknownError")}
      />
    );
  }

  return (
    <>
      {/* Only the ticket prints (an 80 mm kitchen printer); the page does not. */}
      <div className="hidden print:block">
        <KitchenTicket order={order} t={t} locale={locale} qrSvg={await ticketQr(order.id)} />
      </div>

      <div className="space-y-4 print:hidden">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <Link href="/orders" className="text-sm underline">
            {t("order.back")}
          </Link>
          {order.status !== "cancelled" && <PrintTicketButton orderId={order.id} />}
        </div>

        <div className="flex flex-wrap items-center gap-3">
          <h1 className="tl-title">{order.reference}</h1>
          <Pill
            tone={
              order.status === "delivered" ? "good" : order.status === "cancelled" ? "bad" : "info"
            }
          >
            {order.status_label}
          </Pill>
          {order.fulfilment === "pickup" && <Pill tone="info">{t("order.pickup")}</Pill>}
        </div>

        {order.status === "scheduled" && <p className="text-sm text-black/65">{t("order.scheduledNote")}</p>}

        {order.fulfilment === "pickup" && order.status === "ready" && (
          <p className="text-sm text-black/65">{t("order.pickupReady")}</p>
        )}

        {order.delivery_failed && order.status !== "cancelled" && (
          <ErrorPanel title={t("order.deliveryFailed")} detail={t("order.deliveryFailedDetail")} />
        )}

        <StageActions orderId={order.id} stages={order.available_stages} branchId={order.branch?.id ?? null} />

        {order.adjustable && (order.item_lines?.length ?? 0) > 0 && (
          <Card title={t("adjust.title")}>
            <AdjustOrder orderId={order.id} lines={order.item_lines ?? []} />
          </Card>
        )}

        <Card title={t("order.items")}>
          <ul className="divide-y divide-black/10">
            {order.items.map((line, index) => (
              <li key={index} className="py-2">
                <div className="flex items-start gap-3">
                  <span className="font-medium tabular-nums">{line.quantity}×</span>
                  <div className="min-w-0 flex-1">
                    <p className="font-medium">{line.name}</p>
                    {line.modifiers.length > 0 && (
                      <p className="text-sm text-black/60">
                        {line.modifiers.map((m) => m.name).join(", ")}
                      </p>
                    )}
                    {line.notes && <p className="text-sm italic text-black/60">{line.notes}</p>}
                  </div>
                  <span className="tabular-nums">{money(line.line_total_centimes, order.currency)}</span>
                </div>
              </li>
            ))}
          </ul>

          <dl className="mt-3 space-y-1 border-t border-black/10 pt-3 text-sm">
            <div className="flex justify-between">
              <dt>{t("order.subtotal")}</dt>
              <dd className="tabular-nums">{money(order.subtotal_centimes, order.currency)}</dd>
            </div>
            {order.fulfilment !== "pickup" && (
              <div className="flex justify-between">
                <dt>{t("order.deliveryFee")}</dt>
                <dd className="tabular-nums">{money(order.delivery_fee_centimes, order.currency)}</dd>
              </div>
            )}
            {(order.busy_fee_centimes ?? 0) > 0 && (
              <div className="flex justify-between">
                <dt>{t("order.busyFee")}</dt>
                <dd className="tabular-nums">{money(order.busy_fee_centimes ?? 0, order.currency)}</dd>
              </div>
            )}
            {(order.small_order_fee_centimes ?? 0) > 0 && (
              <div className="flex justify-between">
                <dt>{t("order.smallOrderFee")}</dt>
                <dd className="tabular-nums">{money(order.small_order_fee_centimes ?? 0, order.currency)}</dd>
              </div>
            )}
            {order.tax && order.tax.tax_centimes > 0 && (
              <div className="flex justify-between">
                <dt>
                  {order.tax.inclusive
                    ? t("order.taxIncluded", { label: order.tax.label ?? t("order.tax") })
                    : (order.tax.label ?? t("order.tax"))}
                </dt>
                <dd className="tabular-nums">{money(order.tax.tax_centimes, order.currency)}</dd>
              </div>
            )}
            {/* The discount and who pays it (QA R3): without it the sum looked wrong. */}
            {(order.discount?.total_centimes ?? 0) > 0 && order.discount && (
              <div className="flex justify-between" data-testid="order-discount">
                <dt>
                  {t("order.discount")}
                  <span className="block text-xs text-black/65">
                    {order.discount.restaurant_pays_centimes === 0
                      ? t("order.discountTastyLifePays")
                      : order.discount.tastylife_pays_centimes === 0
                        ? t("order.discountYouPay")
                        : t("order.discountShared", {
                            you: money(order.discount.restaurant_pays_centimes, order.currency),
                            tastylife: money(order.discount.tastylife_pays_centimes, order.currency),
                          })}
                  </span>
                </dt>
                <dd className="tabular-nums">−{money(order.discount.total_centimes, order.currency)}</dd>
              </div>
            )}
            {(order.adjustments ?? []).map((a) => (
              <div key={a.id} className="flex justify-between text-black/70">
                <dt>
                  {t("order.adjustmentLine", { quantity: a.quantity, item: a.item })}
                  {a.refund_status === "due" && <span className="block text-xs">{t("order.refundDue")}</span>}
                </dt>
                <dd className="tabular-nums">−{money(a.amount_centimes, order.currency)}</dd>
              </div>
            ))}
            <div className="flex justify-between font-semibold">
              <dt>{t("order.total")}</dt>
              <dd className="tabular-nums">{money(order.total_centimes, order.currency)}</dd>
            </div>
          </dl>

          {/* Refunds and credits settled on this order's disputes (QA D10). */}
          {(order.refunds ?? []).length > 0 && (
            <ul className="mt-3 space-y-1 border-t border-black/10 pt-3 text-sm" data-testid="order-refunds">
              {(order.refunds ?? []).map((r) => (
                <li key={r.dispute_id} className="flex justify-between gap-3">
                  <span>
                    {r.resolution_code === "credit_restaurant" ? t("order.creditToYou") : t("order.refundToCustomer")}
                    <span className="block text-xs text-black/65">
                      {r.resolution_code === "credit_restaurant"
                        ? t("order.addedToStatement")
                        : r.charged_to_restaurant === true
                          ? t("order.takenOffStatement")
                          : r.charged_to_restaurant === false
                            ? t("order.paidByTastyLife")
                            : null}
                    </span>
                  </span>
                  <span className="tabular-nums">
                    {r.resolution_code === "credit_restaurant" ? "+" : "−"}
                    {money(r.amount_centimes, r.currency)}
                  </span>
                </li>
              ))}
            </ul>
          )}

          {(order.driver_tip_centimes ?? 0) > 0 && (
            // The driver's money, shown apart from the total (tracker #54).
            <div className="mt-3 flex justify-between gap-3 border-t border-black/10 pt-3 text-sm text-black/70">
              <span>
                {t("order.driverTip")}
                <span className="block text-xs">{t("order.driverTipNote")}</span>
              </span>
              <span className="tabular-nums">{money(order.driver_tip_centimes ?? 0, order.currency)}</span>
            </div>
          )}
        </Card>

        <Card title={t("order.delivery")}>
          <dl className="space-y-2 text-sm">
            <div className="flex justify-between gap-3">
              <dt className="text-black/60">{t("order.customer")}</dt>
              <dd>{order.customer_name ?? "—"}</dd>
            </div>
            <div className="flex justify-between gap-3">
              <dt className="text-black/60">{t("order.area")}</dt>
              <dd>{order.delivery_area ?? "—"}</dd>
            </div>
            {order.payment_state && (
              <div className="flex justify-between gap-3">
                <dt className="text-black/60">{t("order.payment")}</dt>
                <dd>{t(`payment.${order.payment_state}` as MessageKey)}</dd>
              </div>
            )}
            {order.status === "cancelled" && (
              <div className="flex justify-between gap-3">
                <dt className="text-black/60">{t("order.cancelledBecause")}</dt>
                <dd className="text-right">
                  {order.cancellation_message ?? "—"}
                  {order.cancellation_reason && order.cancellation_reason !== order.cancellation_code && (
                    <span className="block text-xs text-black/60">{order.cancellation_reason}</span>
                  )}
                </dd>
              </div>
            )}
            <div className="flex justify-between gap-3">
              <dt className="text-black/60">{t("order.placed")}</dt>
              <dd>{shortDateTime(order.placed_at, locale)}</dd>
            </div>
            {order.scheduled_for && (
              <div className="flex justify-between gap-3">
                <dt className="text-black/60">{t("order.scheduledFor")}</dt>
                <dd>{shortDateTime(order.scheduled_for, locale)}</dd>
              </div>
            )}
            {order.status === "scheduled" && order.releases_at && (
              <div className="flex justify-between gap-3">
                <dt className="text-black/60">{t("order.releasesAt")}</dt>
                <dd>{shortDateTime(order.releases_at, locale)}</dd>
              </div>
            )}
            {order.released_at && (
              <div className="flex justify-between gap-3">
                <dt className="text-black/60">{t("order.releasedAt")}</dt>
                <dd>{shortDateTime(order.released_at, locale)}</dd>
              </div>
            )}
            {order.estimated_ready_at && !order.ready_at && (
              <div className="flex justify-between gap-3">
                <dt className="text-black/60">{t("order.readyBy")}</dt>
                <dd>{shortDateTime(order.estimated_ready_at, locale)}</dd>
              </div>
            )}
            <div className="flex justify-between gap-3">
              <dt className="text-black/60">{t("order.ready")}</dt>
              <dd>{shortDateTime(order.ready_at, locale)}</dd>
            </div>
            {order.promised_arrival_at && order.fulfilment !== "pickup" && (
              <div className="flex justify-between gap-3">
                <dt className="text-black/60">{t("order.promisedArrival")}</dt>
                <dd className="text-black/70">{shortDateTime(order.promised_arrival_at, locale)}</dd>
              </div>
            )}
            <div className="flex justify-between gap-3">
              <dt className="text-black/60">{t("order.delivered")}</dt>
              <dd>{shortDateTime(order.delivered_at, locale)}</dd>
            </div>
            <div className="flex justify-between gap-3">
              <dt className="text-black/60">{t("order.driver")}</dt>
              <dd>
                {order.driver?.display_name
                  ? `${order.driver.display_name}${
                      order.driver.vehicle_label ? ` · ${order.driver.vehicle_label}` : ""
                    }${order.driver.vehicle_plate ? ` · ${order.driver.vehicle_plate}` : ""}`
                  : t("order.driverNotAssigned")}
              </dd>
            </div>
            {order.driver?.pickup_eta_at && (
              <div className="flex justify-between gap-3">
                <dt className="text-black/60">{t("order.driverArrives")}</dt>
                <dd>{shortDateTime(order.driver.pickup_eta_at, locale)}</dd>
              </div>
            )}
          </dl>

          <p className="mt-3 text-xs text-black/65">
            {/* The driver's own number is never shown. */}
            {t("order.noMasking")}
          </p>
        </Card>

        {/* Disputes on this order: details go on the open one (QA D11). */}
        {(order.disputes ?? []).length > 0 && (
          <Card title={t("money.disputes")}>
            <ul className="space-y-3 text-sm" data-testid="order-disputes">
              {(order.disputes ?? []).map((d) => (
                <li key={d.id} className="rounded-xl border border-black/10 p-3">
                  <p>
                    {d.reason ?? d.reason_code} · {t(`money.disputeStatus.${d.status}`)} ·{" "}
                    <span className="text-black/60">{t(d.opened_by_party === "customer" ? "money.byCustomer" : "money.byYou")}</span>
                  </p>
                  {d.description && <p className="mt-1 text-black/70">{d.description}</p>}
                  {(d.status === "open" || d.status === "investigating") && d.opened_by_party === "restaurant" && (
                    <div className="mt-2">
                      <ActionForm action={commentOnDispute} submitLabel={t("money.addNote")} quiet>
                        <input type="hidden" name="dispute" value={d.id} />
                        <input type="hidden" name="order" value={order.id} />
                        <input name="note" required maxLength={2000} placeholder={t("money.addDetails")} className="min-h-11 min-w-64 rounded-xl border border-black/15 bg-white px-3" />
                      </ActionForm>
                    </div>
                  )}
                </li>
              ))}
            </ul>
          </Card>
        )}

        {(order.status === "delivered" || order.status === "cancelled") &&
          !(order.disputes ?? []).some((d) => d.opened_by_party === "restaurant" && (d.status === "open" || d.status === "investigating")) && (
          <Card title={t("money.reportProblem")}>
            {/* A dispute TastyLife staff look into (audit G-123). */}
            <ActionForm action={openDispute} submitLabel={t("money.openDispute")} quiet>
              <input type="hidden" name="order" value={order.id} />
              <label className="flex flex-col">
                <span className="text-black/65">{t("money.reason")}</span>
                <select name="reason_code" className="min-h-11 rounded-xl border border-black/15 bg-white px-3">
                  {RESTAURANT_DISPUTE_REASONS.map((code) => (
                    <option key={code} value={code}>
                      {t(`money.reasonCode.${code}`)}
                    </option>
                  ))}
                </select>
              </label>
              <input name="description" required minLength={3} maxLength={2000} placeholder={t("money.notePlaceholder")} className="min-h-11 min-w-64 rounded-xl border border-black/15 bg-white px-3" />
            </ActionForm>
          </Card>
        )}
        <Card title={t("ticket.title")}>
          <AutoPrintToggle branchId={order.branch?.id ?? null} />
        </Card>
      </div>
    </>
  );
}
