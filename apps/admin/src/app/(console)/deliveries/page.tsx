import Link from "next/link";

import { DispatchButton } from "@/components/dispatch-button";
import { Card, Empty, LoadFailure, Pill, Table } from "@/components/ui";
import { ApiError, apiPage, money, shortDateTime } from "@/lib/api";
import { stageTone } from "@/lib/rules";
import type { AwaitingDispatch, DeliveryRow } from "@/lib/types";

export const dynamic = "force-dynamic";

const STAGES = [
  "offerPending",
  "assigned",
  "toRestaurant",
  "atRestaurant",
  "pickedUp",
  "toCustomer",
  "arrived",
  "handover",
  "delivered",
  "cancelled",
  "reassigned",
];

export default async function DeliveriesPage({
  searchParams,
}: {
  searchParams: Promise<{ stage?: string; stuck?: string }>;
}) {
  const filters = await searchParams;

  const query = new URLSearchParams({ per_page: "50" });
  // Only stages the backend knows: an unrecognised one is a 422, and a filter
  // typed into the address bar should not break the page.
  if (filters.stage && STAGES.includes(filters.stage)) query.set("stage", filters.stage);
  if (filters.stuck === "1") query.set("stuck", "1");

  let deliveries: DeliveryRow[];
  let total: number | null;

  try {
    const page = await apiPage<DeliveryRow>(`/admin/deliveries?${query}`);
    deliveries = page.items;
    total = page.total;
  } catch (error) {
    return (
      <LoadFailure
        what="deliveries"
        detail={error instanceof ApiError ? error.message : "Unknown error."}
      />
    );
  }

  /*
   * A separate call and a separate failure. These orders have no delivery row
   * at all, so the list below cannot show them however it is filtered - and
   * they are the ones with a customer actually waiting.
   */
  let waiting: AwaitingDispatch[] | null = null;
  try {
    waiting = (await apiPage<AwaitingDispatch>("/admin/orders/awaiting-dispatch")).items;
  } catch {
    waiting = null;
  }

  return (
    <>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <h1 className="text-xl font-semibold">Deliveries</h1>
        <p className="text-sm text-black/50">
          {total === null ? `${deliveries.length} shown` : `${total} in total`}
        </p>
      </div>

      <Card title="Waiting for a driver">
        {waiting === null ? (
          <p className="text-sm text-black/60">
            This queue could not be loaded. The delivery list below is unaffected.
          </p>
        ) : waiting.length === 0 ? (
          <p className="text-sm text-black/60">
            Nothing is sitting ready without a driver.
          </p>
        ) : (
          <>
            <p className="mb-3 text-sm text-black/60">
              The kitchen has finished these and no driver is carrying them. Dispatch does not
              start on its own, so they stay here until somebody sends them out.
            </p>

            <Table
              head={
                <tr>
                  <th className="py-2 pr-3">Order</th>
                  <th className="py-2 pr-3">Restaurant</th>
                  <th className="py-2 pr-3">Total</th>
                  <th className="py-2 pr-3">Ready for</th>
                  <th className="py-2 pr-3">Send it out</th>
                </tr>
              }
            >
              {waiting.map((order) => (
                <tr key={order.id} className="align-top">
                  <td className="py-2 pr-3 font-medium">{order.reference}</td>
                  <td className="py-2 pr-3">
                    {order.restaurant ?? "—"}
                    {order.branch && (
                      <span className="block text-xs text-black/50">{order.branch}</span>
                    )}
                  </td>
                  <td className="py-2 pr-3 tabular-nums">{money(order.total_centimes)}</td>
                  <td className="py-2 pr-3 text-black/60">
                    {order.ready_for_seconds === null
                      ? "—"
                      : `${Math.max(0, Math.round(order.ready_for_seconds / 60))} min`}
                  </td>
                  <td className="py-2 pr-3">
                    <DispatchButton orderId={order.id} reference={order.reference} />
                  </td>
                </tr>
              ))}
            </Table>
          </>
        )}
      </Card>

      <Card>
        <div className="flex flex-wrap gap-2 text-sm">
          <Link
            href="/deliveries"
            className={`rounded-full px-3 py-1 ${!filters.stage && filters.stuck !== "1" ? "bg-ink text-white" : "bg-black/5"}`}
          >
            All
          </Link>
          <Link
            href="/deliveries?stuck=1"
            className={`rounded-full px-3 py-1 ${filters.stuck === "1" ? "bg-ink text-white" : "bg-black/5"}`}
          >
            Not moving
          </Link>
          {["offerPending", "assigned", "toCustomer", "delivered", "cancelled"].map((stage) => (
            <Link
              key={stage}
              href={`/deliveries?stage=${stage}`}
              className={`rounded-full px-3 py-1 ${filters.stage === stage ? "bg-ink text-white" : "bg-black/5"}`}
            >
              {stage}
            </Link>
          ))}
        </div>
      </Card>

      <Card>
        {deliveries.length === 0 ? (
          <Empty
            title="No deliveries match this filter."
            detail="That is the backend's answer, not a failed request."
          />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">Order</th>
                <th className="py-2 pr-3">Stage</th>
                <th className="py-2 pr-3">Restaurant</th>
                <th className="py-2 pr-3">Driver</th>
                <th className="py-2 pr-3">Payout</th>
                <th className="py-2 pr-3">Updated</th>
              </tr>
            }
          >
            {deliveries.map((delivery) => (
              <tr key={delivery.id} className="align-top">
                <td className="py-2 pr-3 font-medium">
                  <Link href={`/deliveries/${delivery.id}`} className="underline">
                    {delivery.order_reference ?? delivery.id.slice(0, 8)}
                  </Link>
                </td>
                <td className="py-2 pr-3">
                  <Pill tone={stageTone(delivery.stage)}>{delivery.stage_label}</Pill>
                </td>
                <td className="py-2 pr-3">
                  {delivery.restaurant ?? "—"}
                  {delivery.branch && (
                    <span className="block text-xs text-black/50">{delivery.branch}</span>
                  )}
                </td>
                <td className="py-2 pr-3">
                  {delivery.driver?.name ?? (
                    <span className="text-black/50">Not assigned</span>
                  )}
                </td>
                <td className="py-2 pr-3 tabular-nums">{money(delivery.payout_centimes)}</td>
                <td className="py-2 pr-3 text-black/60">{shortDateTime(delivery.updated_at)}</td>
              </tr>
            ))}
          </Table>
        )}
      </Card>
    </>
  );
}
