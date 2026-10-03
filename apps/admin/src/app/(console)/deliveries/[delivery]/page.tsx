import Link from "next/link";

import { DeliveryControls } from "@/components/delivery-controls";
import { Card, LoadFailure, Pill, Table } from "@/components/ui";
import { ApiError, api, money, shortDateTime } from "@/lib/api";
import { canIntervene } from "@/lib/rules";
import type { Delivery } from "@/lib/types";

export const dynamic = "force-dynamic";

export default async function DeliveryPage({
  params,
}: {
  params: Promise<{ delivery: string }>;
}) {
  const { delivery: id } = await params;

  let delivery: Delivery;

  try {
    delivery = await api<Delivery>(`/admin/deliveries/${id}`);
  } catch (error) {
    return (
      <LoadFailure
        what="this delivery"
        detail={error instanceof ApiError ? error.message : "Unknown error."}
      />
    );
  }

  const finished = !canIntervene(delivery.stage);

  return (
    <>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <Link href="/deliveries" className="text-sm underline">
            ← Deliveries
          </Link>
          <h1 className="text-xl font-semibold">
            {delivery.order_reference ?? delivery.id.slice(0, 8)}
          </h1>
        </div>
        <Pill tone={finished ? "neutral" : "info"}>{delivery.stage_label}</Pill>
      </div>

      <div className="grid gap-4 md:grid-cols-2">
        <Card title="Delivery">
          <dl className="space-y-2 text-sm">
            <Row label="Restaurant" value={`${delivery.restaurant ?? "—"} · ${delivery.branch ?? "—"}`} />
            <Row label="Driver" value={delivery.driver?.name ?? "Not assigned"} />
            <Row label="Vehicle" value={delivery.driver?.vehicle ?? "—"} />
            <Row label="Payout" value={money(delivery.payout_centimes)} />
            <Row label="Assigned" value={shortDateTime(delivery.assigned_at)} />
            <Row label="Delivered" value={shortDateTime(delivery.delivered_at)} />
            {delivery.cancellation_reason && (
              <Row label="Cancelled because" value={delivery.cancellation_reason} />
            )}
          </dl>

          <p className="mt-4 text-xs text-black/50">
            The customer&apos;s address and the handover code are deliberately not here. The API
            does not return them to this console, so an administrator cannot read the code that
            completes somebody else&apos;s delivery.
          </p>
        </Card>

        <Card title="Dispatch geography">
          <dl className="space-y-2 text-sm">
            <Row label="Restaurant cell" value={delivery.branch_h3 ?? "—"} />
            <Row label="Customer cell" value={delivery.customer_h3 ?? "—"} />
            <Row label="Pickup ETA" value={shortDateTime(delivery.pickup_eta_at)} />
            <Row label="Dropoff ETA" value={shortDateTime(delivery.dropoff_eta_at)} />
          </dl>

          <p className="mt-4 text-xs text-black/50">
            Cells are H3 hexagons, which is how dispatch searches for nearby drivers. ETAs are
            estimated from hex distance, not from road routing — a demo placeholder, and wrong
            wherever the traffic is.
          </p>
        </Card>
      </div>

      <Card title="What happened">
        {delivery.events.length === 0 ? (
          <p className="text-sm text-black/60">No stage changes recorded yet.</p>
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">When</th>
                <th className="py-2 pr-3">Change</th>
                <th className="py-2 pr-3">By</th>
                <th className="py-2 pr-3">Reason</th>
              </tr>
            }
          >
            {delivery.events.map((event, index) => (
              <tr key={`${event.occurred_at}-${index}`}>
                <td className="py-2 pr-3 whitespace-nowrap text-black/60">
                  {shortDateTime(event.occurred_at)}
                </td>
                <td className="py-2 pr-3">
                  {event.from ?? "—"} → <span className="font-medium">{event.to}</span>
                </td>
                <td className="py-2 pr-3">{event.actor_type ?? "—"}</td>
                <td className="py-2 pr-3 text-black/70">{event.reason ?? "—"}</td>
              </tr>
            ))}
          </Table>
        )}
      </Card>

      {finished ? (
        <Card title="Intervene">
          <p className="text-sm text-black/60">
            This delivery has finished. There is nothing left to cancel or reassign.
          </p>
        </Card>
      ) : (
        <DeliveryControls deliveryId={delivery.id} />
      )}
    </>
  );
}

function Row({ label, value }: { label: string; value: string }) {
  return (
    <div className="flex justify-between gap-4">
      <dt className="text-black/50">{label}</dt>
      <dd className="text-right font-medium">{value}</dd>
    </div>
  );
}
