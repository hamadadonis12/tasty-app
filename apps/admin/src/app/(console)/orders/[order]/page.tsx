import Link from "next/link";
import { codeLabel } from "@/lib/labels";

import { Card, Pill, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, api, money, shortDateTime } from "@/lib/api";
import type { AdminOrderDetail } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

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
      <LoadFailure
        what={t("orders.thisOrder")}
        detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")}
      />
    );
  }

  const cur = order.currency;

  return (
    <>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <Link href="/orders" className="text-sm underline">
            {t("orders.title")}
          </Link>
          <h1 className="text-xl font-semibold">{order.reference}</h1>
        </div>
        <Pill tone={order.status === "cancelled" ? "bad" : order.status === "delivered" ? "good" : "info"}>
          {order.status_label}
        </Pill>
      </div>

      <div className="grid gap-4 md:grid-cols-2">
        <Card title={t("orders.summary")}>
          <dl className="space-y-2 text-sm">
            <Row label={t("src_c_promotion_create.restaurant")} value={`${order.restaurant ?? "—"} · ${order.branch ?? "—"}`} />
            <Row label={t("orders.customer")} value={order.customer ? `${order.customer.name} · ${order.customer.phone ?? "—"}` : "—"} />
            <Row label={t("orders.area")} value={order.delivery_area || "—"} />
            <Row label={t("orders.payment")} value={t(`payment.${order.payment_state}` as Parameters<typeof t>[0])} />
            <Row label={t("orders.placed")} value={shortDateTime(order.placed_at, locale)} />
            <Row label={t("src_deliveries_delivery_page.delivered")} value={shortDateTime(order.delivered_at, locale)} />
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
            <Row label={t("src_deliveries_page.total")} value={money(order.total_centimes, cur)} />
          </dl>
        </Card>
      </div>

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
              <td className="py-2 pr-3">{e.by_name ?? (e.by ? t(`actor.${e.by}` as Parameters<typeof t>[0]) : "—")}</td>
              <td className="py-2 pr-3">{e.reason ?? "—"}</td>
            </tr>
          ))}
        </Table>
      </Card>

      {order.deliveries.length > 0 && (
        <Card title={t("src_layout.deliveries")}>
          <ul className="space-y-2 text-sm">
            {order.deliveries.map((d) => (
              <li key={d.id} className="flex items-center justify-between gap-3">
                <Link href={`/deliveries/${d.id}`} className="underline">
                  {d.driver ?? t("src_deliveries_page.not_assigned")}
                </Link>
                <Pill>{d.stage_label}</Pill>
              </li>
            ))}
          </ul>
        </Card>
      )}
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
