import Link from "next/link";

import { ApiError, api, money, shortDateTime } from "@/lib/api";
import { Card, ErrorPanel, Pill } from "@/components/ui";
import { StageActions } from "@/components/stage-actions";
import type { OrderDetail } from "@/lib/types";

export const dynamic = "force-dynamic";

export default async function OrderPage({ params }: { params: Promise<{ order: string }> }) {
  const { order: orderId } = await params;

  let order: OrderDetail;

  try {
    order = await api<OrderDetail>(`/owner/orders/${orderId}`);
  } catch (error) {
    return (
      <ErrorPanel
        title="Could not load this order"
        detail={error instanceof ApiError ? error.message : "Unknown error."}
      />
    );
  }

  return (
    <>
      <Link href="/orders" className="text-sm underline">
        ← All orders
      </Link>

      <div className="flex flex-wrap items-center gap-3">
        <h1 className="text-xl font-semibold">{order.reference}</h1>
        <Pill
          tone={
            order.status === "delivered" ? "good" : order.status === "cancelled" ? "bad" : "info"
          }
        >
          {order.status_label}
        </Pill>
      </div>

      <StageActions orderId={order.id} stages={order.available_stages} />

      <Card title="Items">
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
                <span className="tabular-nums">{money(line.line_total_centimes)}</span>
              </div>
            </li>
          ))}
        </ul>

        <dl className="mt-3 space-y-1 border-t border-black/10 pt-3 text-sm">
          <div className="flex justify-between">
            <dt>Subtotal</dt>
            <dd className="tabular-nums">{money(order.subtotal_centimes)}</dd>
          </div>
          <div className="flex justify-between">
            <dt>Delivery</dt>
            <dd className="tabular-nums">{money(order.delivery_fee_centimes)}</dd>
          </div>
          <div className="flex justify-between font-semibold">
            <dt>Total</dt>
            <dd className="tabular-nums">{money(order.total_centimes)}</dd>
          </div>
        </dl>
      </Card>

      <Card title="Delivery">
        <dl className="space-y-2 text-sm">
          <div className="flex justify-between gap-3">
            <dt className="text-black/60">Placed</dt>
            <dd>{shortDateTime(order.placed_at)}</dd>
          </div>
          <div className="flex justify-between gap-3">
            <dt className="text-black/60">Ready</dt>
            <dd>{shortDateTime(order.ready_at)}</dd>
          </div>
          <div className="flex justify-between gap-3">
            <dt className="text-black/60">Delivered</dt>
            <dd>{shortDateTime(order.delivered_at)}</dd>
          </div>
          <div className="flex justify-between gap-3">
            <dt className="text-black/60">Driver</dt>
            <dd>
              {order.driver?.display_name
                ? `${order.driver.display_name}${
                    order.driver.vehicle_label ? ` · ${order.driver.vehicle_label}` : ""
                  }`
                : "Not assigned yet"}
            </dd>
          </div>
        </dl>

        <p className="mt-3 text-xs text-black/50">
          {/* The driver's own number is never shown. */}
          Calling the driver needs a number-masking provider, which this demo does not have.
        </p>
      </Card>
    </>
  );
}
