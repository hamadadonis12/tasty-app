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
import { BUSINESS_TIME_ZONE } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import { mayRevealPhone } from "@/lib/contact";
import { currentUser } from "@/lib/session";
import { PageHeader } from "@/components/page";
import { Tabs } from "@/components/tabs";
import { CancelDrawer } from "@/components/cancel-drawer";
import { LiveMapView } from "@/components/live-map-view";
import { Popover } from "@/components/menus";
import { mapTiles } from "@/lib/zones-map";
import { waitLength } from "@/lib/format";
import type { OrderOverview } from "@/lib/types";
import type { MessageKey } from "@/lib/i18n/translate";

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

  // The redesign's steps, people, live position and money (older APIs: none).
  const read = await api<OrderOverview>(`/admin/orders/${encodeURIComponent(order.id)}/overview`).catch(() => null);
  const overview = read && Array.isArray(read.steps) && read.people ? read : null;
  const cur = order.currency;
  const permissions = (await currentUser())?.permissions ?? null;
  const can = (p: string) => permissions === null || permissions.includes(p);
  const clock = (iso: string | null) =>
    iso ? new Intl.DateTimeFormat(locale === "en" ? "en-GB" : "fr-FR", { hour: "2-digit", minute: "2-digit", hourCycle: "h23", timeZone: BUSINESS_TIME_ZONE }).format(new Date(iso)) : "—";
  const late = overview?.late_minutes ?? null;
  const driver = overview?.people.driver ?? null;
  const PANEL = "rounded-2xl border bg-surface p-[18px]";
  // The customer's number comes masked; "Show number" for those allowed (audited).
  const reveal = mayRevealPhone(permissions);
  const pill =
    order.status === "cancelled"
      ? "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]"
      : order.status === "delivered"
        ? "bg-[var(--k-good-bg)] text-[var(--k-good-text)]"
        : order.status === "picked_up" || order.status === "dispatched"
          ? "bg-[var(--k-warn-bg)] text-[var(--k-warn-text)]"
          : "bg-[var(--k-info-bg)] text-[var(--k-info-text)]";

  return (
    <>
      <PageHeader
        title={t("od.title", { reference: order.reference })}
        breadcrumbs={[{ label: t("orders.title"), href: "/orders" }]}
        badges={
          <>
            <span className={`inline-flex items-center gap-1.5 rounded-full px-2.5 py-[3px] text-xs font-bold ${pill}`}>
              <span aria-hidden="true" className="h-1.5 w-1.5 rounded-full bg-current" />
              {order.status_label}
            </span>
            {late !== null && (
              <span className="inline-flex items-center gap-1.5 rounded-full bg-[var(--k-bad-bg)] px-2.5 py-[3px] text-xs font-bold text-[var(--k-bad-text)]">
                <span aria-hidden="true" className="h-1.5 w-1.5 rounded-full bg-current" />
                {t("od.late", { duration: waitLength(late, locale) })}
              </span>
            )}
            {order.on_risk_hold && <Pill tone="warn">{t("risk.title")}</Pill>}
          </>
        }
        description={order.fulfilment === "pickup" ? t("ops.pickupOrder") : undefined}
        actions={
          <>
            {order.customer && (
              <Popover label={t("od.callCustomer")} width="w-72" buttonClassName="tl-btn-quiet !h-10 !rounded-xl" button={t("od.callCustomer")}>
                <div className="space-y-2 p-2 text-[13px]">
                  <p className="m-0 font-bold">{order.customer.name}</p>
                  <RevealPhone masked={order.customer.phone} target="order" id={order.id} allowed={reveal} />
                </div>
              </Popover>
            )}
            {driver?.can_reassign && driver.delivery_id && can("admin.delivery.intervene") && (
              <Link href={`/deliveries/${driver.delivery_id}#actions`} className="tl-btn-quiet !h-10 !rounded-xl">
                {t("od.reassign")}
              </Link>
            )}
            {(CANCELLABLE.has(order.status) || order.status === "delivered") && !overview?.cancel.waiting && (
              <CancelDrawer
                orderId={order.id}
                reference={order.reference}
                total={order.total_centimes}
                currency={cur}
                paid={order.paid_at !== null}
                paymentMethod={order.payment_method ?? null}
                driver={driver ? { name: driver.name, company: driver.company } : null}
                restaurant={order.restaurant}
                late={late}
                needsApproval={overview?.cancel.needs_approval ?? false}
                limit={overview?.cancel.limit_minor ?? 0}
                mayApprove={overview?.cancel.may_approve ?? false}
                cancellable={CANCELLABLE.has(order.status)}
                partsGiven={overview?.cancel.parts_given_minor ?? 0}
              />
            )}
          </>
        }
      />

      {overview?.cancel.waiting && (
        <p role="status" className="rounded-[14px] bg-[var(--k-warn-bg)] px-4 py-3 text-[13px] text-[var(--k-warn-text)]">
          {t("cancel.waiting", { name: overview.cancel.waiting.by ?? "—" })}{" "}
          {can("admin.finance.manage") && (
            <Link href="/refunds?filter=approval" className="font-bold underline">
              {t("nav.refunds")}
            </Link>
          )}
        </p>
      )}

      {/* The steps, with the time each one happened (portal redesign). */}
      {overview && (
        <ol className="grid list-none grid-cols-2 gap-x-3 gap-y-3 rounded-2xl border bg-surface p-[18px] sm:grid-cols-5">
          {overview.steps.map((step, i) => {
            const reached = step.at !== null;
            const next = !reached && (i === 0 || overview.steps[i - 1]!.at !== null) && !overview.cancelled_at;
            return (
              <li key={step.key} aria-current={next ? "step" : undefined}>
                <span className={`mb-2 block h-1.5 rounded-full ${reached ? "bg-ink" : next ? "bg-[#ff9930]" : "bg-[var(--kit-row)]"}`} />
                <span className={`block text-[13px] font-bold ${reached || next ? "text-ink" : "text-ink-muted"}`}>{t(`od.step_${step.key}` as MessageKey)}</span>
                <span className="block text-xs text-ink-muted tabular-nums">{clock(step.at)}</span>
              </li>
            );
          })}
        </ol>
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

      <div className="grid gap-3.5 xl:grid-cols-[minmax(0,1.55fr)_minmax(0,1fr)]">
        <div className="flex min-w-0 flex-col gap-3.5">
          {/* Where the driver is, and how far is left (portal redesign). */}
          {overview?.live && (
            <section className="relative overflow-hidden rounded-2xl border bg-surface" aria-label={t("lmap.mapTitle")}>
              <figure className="m-0 [&_[data-testid=live-map]]:h-[240px]">
                <LiveMapView
                  tileUrl={mapTiles().tileUrl}
                  attribution={mapTiles().attribution}
                  centre={overview.live.driver ?? overview.live.restaurant ?? overview.live.customer ?? { lat: -4.325, lng: 15.322 }}
                  fitKey={order.id}
                  label={t("lmap.mapTitle")}
                  orders={[
                    {
                      id: order.id,
                      reference: order.reference,
                      restaurant: order.restaurant ?? "",
                      area: order.delivery_area ?? "",
                      from: overview.live.restaurant,
                      to: overview.live.customer,
                      late: late !== null,
                      waiting: false,
                      selected: true,
                      href: `/orders/${order.id}`,
                    },
                  ]}
                  drivers={
                    overview.live.driver && driver
                      ? [{ id: driver.id, name: driver.name ?? "", at: overview.live.driver, busy: true, fresh: true, label: driver.name ?? "" }]
                      : []
                  }
                />
              </figure>
              <p className="absolute bottom-3.5 left-3.5 z-[500] m-0 rounded-xl bg-[var(--kit-field)] px-3.5 py-2 text-[13px] shadow-md">
                {overview.live.km_left !== null ? (
                  <>
                    <b>{t("od.kmLeft", { km: overview.live.km_left.toLocaleString(locale === "en" ? "en-GB" : "fr-FR") })}</b>
                    {" · "}
                    {overview.live.heading_to === "restaurant" ? t("od.toRestaurant") : overview.live.arrives_at ? t("od.arrivesAbout", { time: clock(overview.live.arrives_at) }) : null}
                  </>
                ) : (
                  t("od.noPosition")
                )}
              </p>
            </section>
          )}

          <section className={PANEL} aria-labelledby="od-activity">
            <h2 id="od-activity" className="m-0 mb-2 text-base font-extrabold">
              {t("od.activity")}
            </h2>
            <Tabs
              label={t("od.activity")}
              items={[
                {
                  id: "timeline",
                  label: t("od.timeline"),
                  content: (
                    <ol className="m-0 list-none space-y-3 p-0 text-[13px]">
                      {[...order.events].reverse().map((e, i) => (
                        <li key={i} className="flex gap-3">
                          <span className="w-12 shrink-0 tabular-nums text-ink-muted">{clock(e.occurred_at)}</span>
                          <span aria-hidden="true" className="mt-1.5 h-2 w-2 shrink-0 rounded-full bg-[#ff9930]" />
                          <span className="min-w-0">
                            <span className="block font-bold">{codeLabel(t, "orderStatus", e.to)}</span>
                            <span className="block text-ink-muted">
                              {[e.by_name ?? (e.by ? codeLabel(t, "actor", e.by) : null), e.reason ? reasonLabel(t, "historyReason", e.reason) : null]
                                .filter((x) => x && x !== "—")
                                .join(" · ")}
                            </span>
                          </span>
                        </li>
                      ))}
                      {order.deliveries.map((d) =>
                        d.proof ? (
                          <li key={d.id}>
                            <DeliveryProof deliveryId={d.id} proof={d.proof} t={t} locale={locale} />
                          </li>
                        ) : null,
                      )}
                    </ol>
                  ),
                },
                ...(order.fulfilment !== "pickup"
                  ? [
                      {
                        id: "chat",
                        label: t("od.chat"),
                        content: (
                          <div className="text-[13px]">
                            <form method="get" action={`/orders/${order.id}/chat`} className="flex flex-wrap items-end gap-2">
                              <label className="flex flex-col text-xs">
                                <span className="text-ink-muted">{t("chat.reason")}</span>
                                <input name="reason" required maxLength={255} className="min-w-64 rounded-lg border px-2 py-1.5 text-sm" />
                              </label>
                              <button type="submit" className="tl-btn-quiet">
                                {t("chat.open")}
                              </button>
                            </form>
                            <p className="mt-2 text-xs text-ink-muted">{t("chat.audited")}</p>
                          </div>
                        ),
                      },
                      { id: "calls", label: t("od.calls"), content: <CallLog orderId={order.id} t={t} locale={locale} /> },
                    ]
                  : []),
                {
                  id: "audit",
                  label: t("od.audit"),
                  count: order.events.length,
                  content: (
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
                          <td className="py-2 pr-3 text-ink-muted">{shortDateTime(e.occurred_at, locale)}</td>
                          <td className="py-2 pr-3">
                            {e.from ? `${codeLabel(t, "orderStatus", e.from)} → ` : ""}
                            {codeLabel(t, "orderStatus", e.to)}
                          </td>
                          <td className="py-2 pr-3">{e.by_name ?? codeLabel(t, "actor", e.by)}</td>
                          <td className="py-2 pr-3">{reasonLabel(t, "historyReason", e.reason)}</td>
                        </tr>
                      ))}
                    </Table>
                  ),
                },
              ]}
            />
          </section>
        </div>

        <div className="flex min-w-0 flex-col gap-3.5">
          <section className={PANEL} aria-labelledby="od-people">
            <h2 id="od-people" className="m-0 mb-1 text-base font-extrabold">
              {t("od.people")}
            </h2>
            <ul className="m-0 list-none p-0 text-[13px]">
              <Person
                label={t("od.customer")}
                name={order.customer?.name ?? "—"}
                href={overview?.people.customer ? `/customers/${overview.people.customer.id}` : undefined}
                detail={order.delivery_area || undefined}
                extra={order.customer ? <RevealPhone masked={order.customer.phone} target="order" id={order.id} allowed={reveal} /> : undefined}
              />
              <Person
                label={t("od.restaurant")}
                name={[order.restaurant, order.branch].filter(Boolean).join(" · ") || "—"}
                href={overview?.people.restaurant?.id ? `/restaurants/${overview.people.restaurant.id}` : undefined}
                detail={
                  overview?.people.restaurant?.ready_at
                    ? t("od.readyAt", { time: clock(overview.people.restaurant.ready_at) })
                    : overview?.people.restaurant?.ready_by
                      ? t("od.readyBy", { time: clock(overview.people.restaurant.ready_by) })
                      : undefined
                }
              />
              <Person
                label={t("od.driver")}
                name={driver ? [driver.name, driver.company ?? "TastyLife"].filter(Boolean).join(" · ") : t("od.noDriver")}
                href={driver ? `/drivers/${driver.id}` : undefined}
                detail={
                  driver
                    ? [driver.vehicle ? codeLabel(t, "vehicle", driver.vehicle) : null, driver.rating !== null ? `★ ${driver.rating}` : null, t("od.liveOrders", { count: driver.live_orders }), driver.phone]
                        .filter(Boolean)
                        .join(" · ")
                    : undefined
                }
              />
            </ul>
          </section>

          <section className={PANEL} aria-labelledby="od-money">
            <h2 id="od-money" className="m-0 mb-2 text-base font-extrabold">
              {t("od.money")}
            </h2>
            <dl className="m-0 space-y-2 text-[13px]">
              {overview ? (
                <>
                  <MoneyRow label={t("od.customerPaid")} hint={order.payment_method ? t(`pay.${order.payment_method}` as MessageKey) : undefined} value={money(overview.money.customer_paid, cur)} strong />
                  <MoneyRow
                    label={t("od.restaurantGets")}
                    hint={overview.money.commission_percent !== null ? t("od.afterCommission", { percent: overview.money.commission_percent }) : t("od.noCommission")}
                    value={money(overview.money.restaurant_gets, cur)}
                  />
                  <MoneyRow label={t("od.driverGets")} hint={overview.money.driver_company ?? undefined} value={money(overview.money.driver_gets, cur)} />
                  <MoneyRow label={t("od.tastylifeKeeps")} hint={t("od.feeAndDelivery")} value={money(overview.money.tastylife_keeps, cur)} />
                  {overview.money.tip > 0 && <p className="m-0 text-xs text-ink-muted">{t("od.tipNote", { amount: money(overview.money.tip, cur) })}</p>}
                </>
              ) : (
                <MoneyRow label={t("src_deliveries_page.total")} value={money(order.total_centimes, cur)} strong />
              )}
            </dl>
            <h3 className="m-0 mb-1 mt-4 text-[13px] font-extrabold">{t("od.items")}</h3>
            <ul className="m-0 list-none divide-y divide-[var(--kit-row)] p-0 text-[13px]">
              {order.items.map((item, i) => (
                <li key={i} className="flex justify-between gap-3 py-1.5">
                  <span className="min-w-0">
                    <span className="block font-semibold">
                      {item.quantity} × {item.name}
                    </span>
                    {item.modifiers.length > 0 && <span className="block text-xs text-ink-muted">{item.modifiers.map((m) => m.name).join(", ")}</span>}
                    {item.notes && <span className="block text-xs text-ink-muted">“{item.notes}”</span>}
                  </span>
                  <span className="tabular-nums">{money(item.line_total_centimes, cur)}</span>
                </li>
              ))}
            </ul>
            <dl className="m-0 mt-2 space-y-1 border-t border-[var(--kit-row)] pt-2 text-[13px]">
              <Row label={t("orders.subtotal")} value={money(order.subtotal_centimes, cur)} />
              <Row label={t("orders.deliveryFee")} value={money(order.delivery_fee_centimes, cur)} />
              {(order.busy_fee_centimes ?? 0) > 0 && (
                <Row label={t("ops.busyFee", { share: money(order.busy_fee_driver_share_centimes ?? 0, cur) })} value={money(order.busy_fee_centimes ?? 0, cur)} />
              )}
              {order.small_order_fee_centimes > 0 && <Row label={t("ops.smallOrderFee")} value={money(order.small_order_fee_centimes, cur)} />}
              {order.tax.tax_centimes > 0 && (
                <Row label={order.tax.inclusive ? t("ops.taxIncluded", { label: order.tax.label ?? t("ops.tax") }) : (order.tax.label ?? t("ops.tax"))} value={money(order.tax.tax_centimes, cur)} />
              )}
              {order.adjustments.map((a) => (
                <Row key={a.id} label={`${t("ops.takenOff", { quantity: a.quantity, item: a.item })}${a.refund_status === "due" ? ` · ${t("ops.refundDue")}` : ""}`} value={`−${money(a.amount_centimes, cur)}`} />
              ))}
              <Row label={t("src_deliveries_page.total")} value={money(order.total_centimes, cur)} />
            </dl>
          </section>

          <section className={PANEL} aria-labelledby="od-details">
            <h2 id="od-details" className="m-0 mb-2 text-base font-extrabold">
              {t("orders.summary")}
            </h2>
            <dl className="m-0 space-y-2 text-[13px]">
              <Row label={t("orders.payment")} value={t(`payment.${order.payment_state}` as Parameters<typeof t>[0])} />
              <Row label={t("orders.placed")} value={shortDateTime(order.placed_at, locale)} />
              {order.scheduled_for && <Row label={t("orders.scheduledFor")} value={shortDateTime(order.scheduled_for, locale)} />}
              {order.released_at && <Row label={t("orders.releasedAt")} value={shortDateTime(order.released_at, locale)} />}
              {order.leave_at_door && <Row label={t("orders.leaveAtDoor")} value="✓" />}
              <Row label={t("src_deliveries_delivery_page.delivered")} value={shortDateTime(order.delivered_at, locale)} />
              {order.cash_collected_centimes !== null && <Row label={t("orders.cashCollected")} value={money(order.cash_collected_centimes, cur)} />}
              {order.cancelled_at && (
                <>
                  <Row label={t("orders.cancelled")} value={shortDateTime(order.cancelled_at, locale)} />
                  <Row label={t("orders.reason")} value={order.cancellation_reason ?? "—"} />
                  {order.cancellation_message && <Row label={t("orders.customerTold")} value={order.cancellation_message} />}
                </>
              )}
              {order.deliveries.map((d) => (
                <Row key={d.id} label={t("src_layout.deliveries")} value={<Link href={`/deliveries/${d.id}`} className="underline">{`${d.driver ?? t("src_deliveries_page.not_assigned")} · ${d.stage_label}`}</Link>} />
              ))}
            </dl>
          </section>
        </div>
      </div>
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

function Person({ label, name, detail, href, extra }: { label: string; name: string; detail?: string; href?: string; extra?: React.ReactNode }) {
  const initials = name
    .split(/[\s·]+/)
    .filter((w) => /^[\p{L}\p{N}]/u.test(w))
    .slice(0, 2)
    .map((w) => w[0]!.toUpperCase())
    .join("");
  return (
    <li className="flex items-center gap-3 border-t border-[var(--kit-row)] py-2.5 first:border-t-0">
      <span aria-hidden="true" className="inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-full bg-[var(--k-avatar-bg)] text-xs font-extrabold text-[#141414]">
        {initials || "·"}
      </span>
      <span className="min-w-0 flex-1">
        <span className="block text-[11px] text-ink-muted">{label}</span>
        {href ? (
          <Link href={href} className="block truncate font-bold hover:underline">
            {name}
          </Link>
        ) : (
          <span className="block truncate font-bold">{name}</span>
        )}
        {detail && <span className="block truncate text-xs text-ink-muted">{detail}</span>}
        {extra && <span className="mt-1 block text-xs">{extra}</span>}
      </span>
    </li>
  );
}

function MoneyRow({ label, hint, value, strong = false }: { label: string; hint?: string; value: string; strong?: boolean }) {
  return (
    <div className="flex items-baseline justify-between gap-3">
      <dt className="text-ink-muted">
        {label}
        {hint && <span className="text-xs"> · {hint}</span>}
      </dt>
      <dd className={`m-0 text-right tabular-nums ${strong ? "font-extrabold" : "font-bold"}`}>{value}</dd>
    </div>
  );
}
