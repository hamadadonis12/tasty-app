"use client";

import { useActionState, useState } from "react";

import { changeRestaurantStatus } from "@/lib/actions";
import { statusNeedsReason } from "@/lib/rules";
import { Card, ErrorPanel } from "./ui";

/**
 * Turning a restaurant on or off.
 *
 * Suspending one stops its orders immediately, which is why anything other
 * than activating demands a reason: the owner sees it, and so does the audit
 * trail.
 */
export function RestaurantStatusForm({
  restaurantId,
  current,
}: {
  restaurantId: string;
  current: string;
}) {
  const [state, submit, pending] = useActionState(changeRestaurantStatus, null);
  const [status, setStatus] = useState(current);

  return (
    <Card title="Status">
      <form action={submit} className="space-y-3">
        <input type="hidden" name="restaurant" value={restaurantId} />

        <div>
          <label htmlFor="status" className="block text-sm font-medium">
            Set status
          </label>
          <select
            id="status"
            name="status"
            value={status}
            onChange={(event) => setStatus(event.target.value)}
            className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-2 text-sm"
          >
            <option value="active">Active — takes orders</option>
            <option value="pending">Pending — not yet live</option>
            <option value="suspended">Suspended — stops orders now</option>
          </select>
        </div>

        <div>
          <label htmlFor="status-reason" className="block text-sm font-medium">
            Reason {statusNeedsReason(status) ? null : <span className="text-black/50">(optional)</span>}
          </label>
          <input
            id="status-reason"
            name="reason"
            required={statusNeedsReason(status)}
            placeholder="Shown to the owner"
            className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-2 text-sm"
          />
        </div>

        {state && !state.ok && <ErrorPanel title="Not changed" detail={state.message} />}
        {state?.ok && (
          <p role="status" className="text-sm font-medium text-emerald-800">
            {state.message}
          </p>
        )}

        <button
          type="submit"
          disabled={pending || status === current}
          className={`rounded-xl px-4 py-2 text-sm font-semibold disabled:opacity-60 ${
            status === "suspended" ? "bg-red-700 text-white" : "bg-ink text-white"
          }`}
        >
          {pending ? "Saving…" : status === current ? "No change" : `Set ${status}`}
        </button>
      </form>
    </Card>
  );
}
