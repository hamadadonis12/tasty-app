import Link from "next/link";

import { ActionForm } from "@/components/action-form";
import { commentOnDispute, openDispute } from "@/lib/catalogue-actions";
import { RESTAURANT_DISPUTE_REASONS } from "@/lib/catalogue-types";
import { ApiError, api, clock, money } from "@/lib/api";
import { ErrorPanel, Pill, type Tone } from "@/components/ui";
import { StageActions } from "@/components/stage-actions";
import { AdjustOrder } from "@/components/adjust-order";
import { KitchenTicket } from "@/components/kitchen-ticket";
import { ticketQr } from "@/lib/ticket-qr";
import { PrintTicketButton } from "@/components/print-ticket";
import { SetCrumbs } from "@/components/app-shell";
import { OrderHelp } from "@/components/order-help";
import { ApproachMap } from "@/components/approach-map";
import { CallButton, MessageButton, OrderContact } from "@/components/order-contact";
import { ChangeDriver } from "@/components/change-driver";
import { mapTiles } from "@/lib/map-tiles";

/** The time this page is drawn. Server-only; awaited so it reads as one input. */
async function requestTime(): Promise<string> {
  return new Date().toISOString();
}
import type { OrderDetail, OrderPageDetail } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";

export const dynamic = "force-dynamic";

const STATUS_TONE: Record<string, Tone> = {
  placed: "brand",
  scheduled: "neutral",
  accepted: "info",
  preparing: "warn",
  ready: "good",
  picked_up: "info",
  delivered: "good",
  cancelled: "bad",
};

/** The steps a delivery order goes through, in order, for the timing card. */
const STEPS = ["placed", "accepted", "preparing", "ready", "picked_up", "delivered"] as const;

const PANEL = "rounded-panel border bg-surface p-5";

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

  // The page's extra facts. An older API without them still shows the order.
  const extra = await api<OrderPageDetail>(`/owner/orders/${orderId}/detail`).catch(() => null);
  const detail = extra && typeof extra === "object" && "restaurant_money" in extra ? extra : null;
  const isPickup = order.fulfilment === "pickup";
  const driver = order.driver;
  // "Change" asks TastyLife for another driver while one is on the way.
  const driverChangeable = !isPickup && !!driver && !["delivered", "cancelled", "completed"].includes(order.status);
  const pickupCode = detail?.driver?.pickup_code ?? null;
  const ordersHere = detail?.customer_orders_here ?? 0;
  const methodLabel = order.payment_method ? t(`order.method.${order.payment_method}` as MessageKey) : null;
  const notes = order.items.filter((line) => line.notes);
  const now = new Date(await requestTime()).getTime();
  const readyBy = order.estimated_ready_at ?? null;
  const late = readyBy && !order.ready_at && order.status !== "cancelled" ? Math.floor((now - new Date(readyBy).getTime()) / 60000) : 0;
  const etaMinutes = driver?.pickup_eta_at ? Math.max(0, Math.round((new Date(driver.pickup_eta_at).getTime() - now) / 60000)) : null;
  const reached = new Map((detail?.timeline ?? []).map((e) => [e.status, e]));
  // The order's own times fill any step the event list lacks, so the card
  // never shows "–" for a step the kitchen ticket prints a time for.
  for (const [step, at] of [["placed", order.placed_at], ["accepted", order.accepted_at], ["ready", order.ready_at], ["delivered", order.delivered_at]] as const) {
    if (at && !reached.get(step)?.at) reached.set(step, { status: step, at, by: reached.get(step)?.by ?? null });
  }
  const steps = isPickup ? STEPS.filter((s) => s !== "picked_up") : STEPS;
  const currentIndex = steps.findIndex((s) => s === order.status);
  const support = detail?.support;
  const initials = (order.customer_name ?? "?")
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => part[0]?.toUpperCase())
    .join("");

  return (
    <>
      <SetCrumbs crumbs={[{ label: order.reference }]} />

      {/* Only the ticket prints (an 80 mm kitchen printer); the page does not. */}
      <div className="hidden print:block">
        <KitchenTicket order={order} t={t} locale={locale} qrSvg={await ticketQr(order.id)} />
      </div>

      <OrderContact
        orderId={order.id}
        reference={order.reference}
        hasDriver={!isPickup && Boolean(driver?.display_name)}
        driverName={driver?.display_name ?? null}
        customerName={order.customer_name ?? null}
      >
      <div className="space-y-5 print:hidden">
        <header className="flex flex-wrap items-start justify-between gap-4">
          <div className="flex min-w-0 items-start gap-4">
            <Link
              href="/orders"
              aria-label={t("order.back")}
              className="inline-flex h-11 w-11 shrink-0 items-center justify-center rounded-control border border-line-strong bg-surface text-lg hover:bg-muted"
            >
              <span aria-hidden="true">←</span>
            </Link>
            <div className="min-w-0">
              <div className="flex flex-wrap items-center gap-2">
                <h1 className="tl-title">{order.reference}</h1>
                <Pill tone={STATUS_TONE[order.status] ?? "neutral"}>{order.status_label}</Pill>
                <Pill tone="info">{isPickup ? t("order.pickup") : t("order.delivery")}</Pill>
                {order.payment_state && (
                  <Pill tone={order.payment_state === "paid" ? "good" : order.payment_state === "cash_on_delivery" ? "neutral" : "warn"}>
                    {t(`payment.${order.payment_state}` as MessageKey)}
                    {order.payment_state === "paid" && methodLabel && order.payment_method !== "cash" ? ` · ${methodLabel}` : ""}
                  </Pill>
                )}
              </div>
              <p className="mt-1 text-sm text-ink-muted">
                {t("order.placedAt", { time: clock(order.placed_at, locale) })}
                {order.branch?.name ? ` · ${order.branch.name}` : ""}
                {ordersHere > 1 ? ` · ${t("order.nthFromCustomer", { count: ordersHere })}` : ordersHere === 1 ? ` · ${t("order.firstFromCustomer")}` : ""}
              </p>
            </div>
          </div>
          <div className="flex flex-wrap items-start gap-2">
            {order.status !== "cancelled" && <PrintTicketButton orderId={order.id} />}
            <OrderHelp reference={order.reference} support={support ?? null} />
            <StageActions orderId={order.id} stages={order.available_stages} branchId={order.branch?.id ?? null} show="forward" />
          </div>
        </header>

        {order.status === "scheduled" && <p className="text-sm text-ink-muted">{t("order.scheduledNote")}</p>}
        {isPickup && order.status === "ready" && <p className="text-sm text-ink-muted">{t("order.pickupReady")}</p>}
        {order.delivery_failed && order.status !== "cancelled" && (
          <ErrorPanel title={t("order.deliveryFailed")} detail={t("order.deliveryFailedDetail")} />
        )}

        <div className="grid items-start gap-4 xl:grid-cols-[1.1fr_1fr_1fr]">
          {/* Column 1: the driver coming for the food. */}
          <section className="rounded-panel bg-[#2B2826] p-5 text-snow shadow-[0_18px_40px_rgba(20,16,12,.22)]" aria-labelledby="driver-title">
            <div className="flex items-center justify-between gap-3">
              <h2 id="driver-title" className="text-[0.9375rem] font-extrabold text-snow/80">
                {isPickup ? t("order.collectTitle") : t("order.assignedDriver")}
              </h2>
              {!isPickup && driver?.stage_label && (
                <span className="rounded-full bg-[#1E9E5A] px-2.5 py-0.5 text-xs font-bold text-snow">{driver.stage_label}</span>
              )}
            </div>

            {isPickup ? (
              <p className="mt-4 text-sm text-snow/70">{t("order.collectBody")}</p>
            ) : !driver?.display_name ? (
              <div className="mt-4 space-y-2">
                <p className="text-lg font-extrabold">{t("order.driverNotAssigned")}</p>
                <p className="text-sm text-snow/65">{t("order.driverSoon")}</p>
              </div>
            ) : (
              <>
                <div className="mt-4 flex items-center gap-3">
                  {detail?.driver?.photo_url ? (
                    // eslint-disable-next-line @next/next/no-img-element
                    <img src={detail.driver.photo_url} alt="" className="h-14 w-14 rounded-full object-cover" />
                  ) : (
                    <span aria-hidden="true" className="inline-flex h-14 w-14 items-center justify-center rounded-full bg-snow/10 text-lg font-extrabold">
                      {driver.display_name.slice(0, 1)}
                    </span>
                  )}
                  <div className="min-w-0">
                    <p className="truncate text-xl font-extrabold">{driver.display_name}</p>
                    <p className="text-sm text-snow/65">
                      {detail?.driver?.rating != null
                        ? `★ ${detail.driver.rating.toFixed(1)} · ${t("order.ratingsCount", { count: detail.driver.rating_count })}`
                        : t("order.noRatingsYet")}
                      {` · ${t("order.tastyLifeDriver")}`}
                    </p>
                  </div>
                </div>

                <dl className="mt-4 grid grid-cols-3 gap-2">
                  <div className="rounded-xl bg-snow/[.07] p-3">
                    <dt className="text-xs text-snow/60">{t("order.arrives")}</dt>
                    <dd className="text-lg font-extrabold tabular-nums">{driver.pickup_eta_at ? clock(driver.pickup_eta_at, locale) : "—"}</dd>
                    {etaMinutes !== null && <dd className="text-xs text-snow/60">{t("order.inMinutes", { minutes: etaMinutes })}</dd>}
                  </div>
                  <div className="rounded-xl bg-snow/[.07] p-3">
                    <dt className="text-xs text-snow/60">{t("order.vehicle")}</dt>
                    <dd className="text-lg font-extrabold">{driver.vehicle_label ?? driver.vehicle_type ?? "—"}</dd>
                    {driver.vehicle_plate && <dd className="text-xs text-snow/60">{driver.vehicle_plate}</dd>}
                  </div>
                  <div className="rounded-xl bg-snow/[.07] p-3">
                    <dt className="text-xs text-snow/60">{t("order.pickupCode")}</dt>
                    <dd className="text-lg font-extrabold tabular-nums text-[#FFB25E]">{pickupCode ?? "—"}</dd>
                    {pickupCode && <dd className="text-xs text-snow/60">{t("order.askTheDriver")}</dd>}
                  </div>
                </dl>

                {detail?.approach?.branch && (
                  <div className="mt-4">
                    <ApproachMap
                      driver={detail.approach.driver ? { lat: detail.approach.driver.lat, lng: detail.approach.driver.lng } : null}
                      branch={detail.approach.branch}
                      label={t("order.mapLabel")}
                      {...mapTiles()}
                    />
                  </div>
                )}
              </>
            )}

            {!isPickup && driver?.display_name && (
              <div className={`mt-4 grid gap-2 ${driverChangeable ? "grid-cols-[1fr_1fr_auto]" : "grid-cols-2"}`}>
                <CallButton orderId={order.id} who="driver" className="inline-flex min-h-11 items-center justify-center gap-2 rounded-control bg-[#FF9930] text-sm font-bold text-[#141414] disabled:opacity-50">
                  {t("contact.callDriver")}
                </CallButton>
                <MessageButton thread="driver" className="inline-flex min-h-11 items-center justify-center rounded-control bg-snow/10 text-sm font-bold text-snow hover:bg-snow/15">
                  {t("contact.message")}
                </MessageButton>
                {driverChangeable && <ChangeDriver orderId={order.id} />}
              </div>
            )}
            <p className="mt-3 text-xs text-snow/55">{t("contact.noNumbers")}</p>
          </section>

          {/* Column 2: what was ordered and the money. */}
          <div className="space-y-4">
            <section className={PANEL} aria-labelledby="items-title">
              <h2 id="items-title" className="text-[0.9375rem] font-extrabold">
                {t("order.itemsCount", { count: order.items.reduce((n, l) => n + l.quantity, 0) })}
              </h2>
              <ul className="mt-2 divide-y divide-line">
                {order.items.map((line, index) => (
                  <li key={index} className="flex items-start justify-between gap-3 py-2.5">
                    <div className="min-w-0">
                      <p className="font-bold">
                        {line.quantity} × {line.name}
                      </p>
                      {(line.modifiers.length > 0 || (line.components ?? []).length > 0) && (
                        <p className="text-xs text-ink-muted">
                          {[...line.modifiers.map((m) => m.name), ...(line.components ?? []).map((c) => `${c.quantity}× ${c.name}`)].join(" · ")}
                        </p>
                      )}
                    </div>
                    <span className="font-bold tabular-nums">{money(line.line_total_centimes, order.currency)}</span>
                  </li>
                ))}
              </ul>

              {notes.length > 0 && (
                <div className="mt-2 space-y-1 rounded-xl bg-warning-soft px-3 py-2 text-sm">
                  {notes.map((line, index) => (
                    <p key={index}>
                      <span className="font-bold">{t("order.customerNote")}</span> {line.name}: {line.notes}
                    </p>
                  ))}
                </div>
              )}

          <dl className="mt-3 space-y-1 border-t border-line pt-3 text-sm text-ink-muted">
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
                    <span className="block text-xs text-ink-subtle">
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
                <div key={a.id} className="flex justify-between ">
                  <dt>
                    {t("order.adjustmentLine", { quantity: a.quantity, item: a.item })}
                    {a.refund_status === "due" && <span className="block text-xs">{t("order.refundDue")}</span>}
                  </dt>
                  <dd className="tabular-nums">−{money(a.amount_centimes, order.currency)}</dd>
                </div>
              ))}
            </dl>

              <div className="mt-3 flex items-baseline justify-between border-t border-line pt-3">
                <span className="text-base font-extrabold">{t("order.customerPaid")}</span>
                <span className="text-lg font-extrabold tabular-nums">{money(order.total_centimes, order.currency)}</span>
              </div>
              {detail && (
                <div className="mt-2 flex items-center justify-between rounded-xl bg-success-soft px-3 py-2 text-success" data-testid="restaurant-receives">
                  <span className="text-sm font-medium">
                    {detail.restaurant_money.fee_percent !== null
                      ? t("order.youReceiveAfter", { percent: detail.restaurant_money.fee_percent })
                      : t("order.youReceive")}
                  </span>
                  <span className="font-extrabold tabular-nums">{money(detail.restaurant_money.receives_centimes, order.currency)}</span>
                </div>
              )}

          {/* Refunds and credits settled on this order's disputes (QA D10). */}
            {(order.refunds ?? []).length > 0 && (
              <ul className="mt-3 space-y-1 border-t border-line pt-3 text-sm" data-testid="order-refunds">
                {(order.refunds ?? []).map((r) => (
                  <li key={r.dispute_id} className="flex justify-between gap-3">
                    <span>
                      {r.resolution_code === "credit_restaurant" ? t("order.creditToYou") : t("order.refundToCustomer")}
                      <span className="block text-xs text-ink-subtle">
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
              <div className="mt-3 flex justify-between gap-3 border-t border-line pt-3 text-sm text-ink-muted">
                <span>
                  {t("order.driverTip")}
                  <span className="block text-xs">{t("order.driverTipNote")}</span>
                </span>
                <span className="tabular-nums">{money(order.driver_tip_centimes ?? 0, order.currency)}</span>
              </div>
            )}
            </section>

            {order.adjustable && (order.item_lines?.length ?? 0) > 0 && (
              <section className={PANEL} aria-labelledby="adjust-title">
                <h2 id="adjust-title" className="font-extrabold">{t("order.ranOut")}</h2>
                <p className="mb-3 text-sm text-ink-muted">{t("order.ranOutBody")}</p>
                <AdjustOrder orderId={order.id} lines={order.item_lines ?? []} />
              </section>
            )}

            {/* Disputes on this order: details go on the open one (QA D11). */}
            {(order.disputes ?? []).length > 0 && (
              <section className={PANEL}>
                <h2 className="mb-2 text-[0.9375rem] font-extrabold">{t("money.disputes")}</h2>
                <ul className="space-y-3 text-sm" data-testid="order-disputes">
                  {(order.disputes ?? []).map((d) => (
                    <li key={d.id} className="rounded-xl border border-line p-3">
                      <p>
                        {d.reason ?? d.reason_code} · {t(`money.disputeStatus.${d.status}`)} ·{" "}
                        <span className="text-ink-muted">{t(d.opened_by_party === "customer" ? "money.byCustomer" : "money.byYou")}</span>
                      </p>
                      {d.description && <p className="mt-1 text-ink-muted">{d.description}</p>}
                      {(d.status === "open" || d.status === "investigating") && d.opened_by_party === "restaurant" && (
                        <div className="mt-2">
                          <ActionForm action={commentOnDispute} submitLabel={t("money.addNote")} quiet>
                            <input type="hidden" name="dispute" value={d.id} />
                            <input type="hidden" name="order" value={order.id} />
                            <input name="note" required maxLength={2000} placeholder={t("money.addDetails")} className="min-h-11 min-w-64 rounded-xl border border-line-strong bg-snow px-3" />
                          </ActionForm>
                        </div>
                      )}
                    </li>
                  ))}
                </ul>
              </section>
            )}

            {(order.status === "delivered" || order.status === "cancelled") &&
              !(order.disputes ?? []).some((d) => d.opened_by_party === "restaurant" && (d.status === "open" || d.status === "investigating")) && (
              <section className={PANEL}>
                <h2 className="mb-2 text-[0.9375rem] font-extrabold">{t("money.reportProblem")}</h2>
                {/* A dispute TastyLife staff look into (audit G-123). */}
                <ActionForm action={openDispute} submitLabel={t("money.openDispute")} quiet>
                  <input type="hidden" name="order" value={order.id} />
                  <label className="flex flex-col">
                    <span className="text-ink-muted">{t("money.reason")}</span>
                    <select name="reason_code" className="min-h-11 rounded-xl border border-line-strong bg-snow px-3">
                      {RESTAURANT_DISPUTE_REASONS.map((code) => (
                        <option key={code} value={code}>
                          {t(`money.reasonCode.${code}`)}
                        </option>
                      ))}
                    </select>
                  </label>
                  <input name="description" required minLength={3} maxLength={2000} placeholder={t("money.notePlaceholder")} className="min-h-11 min-w-64 rounded-xl border border-line-strong bg-snow px-3" />
                </ActionForm>
              </section>
            )}
          </div>

          {/* Column 3: who it is for and the clock. */}
          <div className="space-y-4">
            <section className={PANEL} aria-labelledby="customer-title">
              <h2 id="customer-title" className="text-[0.9375rem] font-extrabold">{t("order.customer")}</h2>
              <div className="mt-3 flex items-center gap-3">
                <span aria-hidden="true" className="inline-flex h-11 w-11 items-center justify-center rounded-full bg-brand-soft text-sm font-extrabold text-brand-text">
                  {initials}
                </span>
                <div className="min-w-0">
                  <p className="truncate font-extrabold">{order.customer_name ?? "—"}</p>
                  <p className="text-xs text-ink-muted">
                    {ordersHere > 1 ? t("order.nthOrder", { count: ordersHere }) : t("order.firstOrder")}
                  </p>
                </div>
              </div>
              {!isPickup && (
                <p className="mt-3 text-sm text-ink-muted">
                  {order.delivery_area ?? "—"}
                  <span className="block text-xs">{t("order.areaOnly")}</span>
                </p>
              )}
              <div className="mt-3 grid grid-cols-2 gap-2">
                <CallButton orderId={order.id} who="customer" className="inline-flex min-h-10 items-center justify-center rounded-control border border-line-strong bg-surface text-sm font-bold hover:bg-muted disabled:opacity-50">
                  {t("contact.call", { name: "" }).trim()}
                </CallButton>
                <MessageButton thread="customer" className="inline-flex min-h-10 items-center justify-center rounded-control border border-line-strong bg-surface text-sm font-bold hover:bg-muted">
                  {t("contact.message")}
                </MessageButton>
              </div>
              {order.status === "cancelled" && (
                <p className="mt-3 rounded-xl bg-danger-soft px-3 py-2 text-sm text-danger">
                  <span className="font-bold">{t("order.cancelledBecause")}</span> {order.cancellation_message ?? "—"}
                  {order.cancellation_reason && order.cancellation_reason !== order.cancellation_code && (
                    <span className="block text-xs">{order.cancellation_reason}</span>
                  )}
                </p>
              )}
            </section>

            <section className={PANEL} aria-labelledby="timing-title">
              <h2 id="timing-title" className="text-[0.9375rem] font-extrabold">{t("order.timing")}</h2>
              <div className="mt-3 grid grid-cols-2 gap-2">
                <div className={`rounded-xl p-3 ${late > 0 ? "bg-danger-soft text-danger" : "bg-muted"}`}>
                  <p className="text-xs opacity-80">{order.ready_at ? t("order.ready") : t("order.readyByShort")}</p>
                  <p className="text-lg font-extrabold tabular-nums">{clock(order.ready_at ?? readyBy, locale)}</p>
                  {late > 0 && <p className="text-xs">{t("order.lateBy", { minutes: late })}</p>}
                </div>
                <div className="rounded-xl bg-muted p-3">
                  <p className="text-xs text-ink-muted">{isPickup ? t("order.scheduledFor") : t("order.customerTold")}</p>
                  <p className="text-lg font-extrabold tabular-nums">
                    {clock(isPickup ? (order.scheduled_for ?? readyBy) : (order.promised_arrival_at ?? null), locale)}
                  </p>
                </div>
              </div>

              <ol className="mt-3 space-y-2 text-sm">
                {order.status === "cancelled" ? (
                  <>
                    {(detail?.timeline ?? []).map((e, index) => (
                      <li key={index} className="flex items-center justify-between gap-3">
                        <span className="flex items-center gap-2">
                          <span aria-hidden="true" className={`h-2 w-2 rounded-full ${e.status === "cancelled" ? "bg-danger" : "bg-success"}`} />
                          {t(`order.step.${e.status}` as MessageKey)}
                          {e.by ? ` · ${t("order.byPerson", { name: e.by })}` : ""}
                        </span>
                        <span className="tabular-nums text-ink-muted">{clock(e.at, locale)}</span>
                      </li>
                    ))}
                  </>
                ) : (
                  steps.map((step, index) => {
                    const event = reached.get(step);
                    const done = index <= currentIndex;
                    const current = index === currentIndex && step !== "delivered";
                    return (
                      <li key={step} className="flex items-center justify-between gap-3">
                        <span className={`flex items-center gap-2 ${current ? "font-bold" : done ? "" : "text-ink-subtle"}`}>
                          <span
                            aria-hidden="true"
                            className={`h-2 w-2 rounded-full ${current ? "bg-warning" : done ? "bg-success" : "border border-line-strong"}`}
                          />
                          {t(`order.step.${step}` as MessageKey)}
                          {event?.by ? ` · ${t("order.byPerson", { name: event.by })}` : ""}
                          {step === "accepted" && driver?.display_name && index < currentIndex ? "" : ""}
                        </span>
                        <span className="tabular-nums text-ink-muted">
                          {event?.at ? clock(event.at, locale) : current ? t("order.now") : "–"}
                        </span>
                      </li>
                    );
                  })
                )}
              </ol>

              <div className="mt-4">
                <StageActions orderId={order.id} stages={order.available_stages} branchId={order.branch?.id ?? null} show="cancel" />
              </div>
            </section>

          </div>
        </div>
      </div>
      </OrderContact>
    </>
  );
}
