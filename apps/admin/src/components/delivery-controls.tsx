"use client";

import { useActionState } from "react";

import { cancelDelivery, reassignDelivery, type ActionResult } from "@/lib/actions";
import { Card, ErrorPanel } from "./ui";

/**
 * The two things an administrator can do to a delivery in flight.
 *
 * Both take a mandatory reason, both are recorded against the administrator's
 * name, and neither is a one-tap button: a delivery already on a bike affects
 * a rider's evening and a customer waiting for dinner, so the form asks for
 * the reason before it will submit at all.
 */
export function DeliveryControls({ deliveryId }: { deliveryId: string }) {
  return (
    <div className="grid gap-4 md:grid-cols-2">
      <Intervention
        title="Reassign"
        explanation="Takes the delivery off this driver and offers it again. Use it when a rider has gone quiet."
        verb="Reassign to dispatch"
        action={reassignDelivery}
        deliveryId={deliveryId}
        destructive={false}
      />
      <Intervention
        title="Cancel"
        explanation="Ends the delivery. The customer's order is cancelled with it, and nobody is paid for it."
        verb="Cancel this delivery"
        action={cancelDelivery}
        deliveryId={deliveryId}
        destructive
      />
    </div>
  );
}

function Intervention({
  title,
  explanation,
  verb,
  action,
  deliveryId,
  destructive,
}: {
  title: string;
  explanation: string;
  verb: string;
  action: (state: ActionResult | null, formData: FormData) => Promise<ActionResult>;
  deliveryId: string;
  destructive: boolean;
}) {
  const [state, submit, pending] = useActionState(action, null);

  return (
    <Card title={title}>
      <p className="text-sm text-black/60">{explanation}</p>

      <form action={submit} className="mt-3 space-y-3">
        <input type="hidden" name="delivery" value={deliveryId} />

        <div>
          <label htmlFor={`${title}-reason`} className="block text-sm font-medium">
            Reason
          </label>
          <input
            id={`${title}-reason`}
            name="reason"
            required
            minLength={3}
            placeholder="Recorded in the audit trail"
            className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-2 text-sm"
          />
        </div>

        {state && !state.ok && <ErrorPanel title="Not done" detail={state.message} />}
        {state?.ok && (
          <p role="status" className="text-sm font-medium text-emerald-800">
            {state.message}
          </p>
        )}

        <button
          type="submit"
          disabled={pending}
          className={`w-full rounded-xl px-4 py-2 text-sm font-semibold disabled:opacity-60 ${
            destructive ? "bg-red-700 text-white" : "border border-black/20"
          }`}
        >
          {pending ? "Working…" : verb}
        </button>
      </form>
    </Card>
  );
}
