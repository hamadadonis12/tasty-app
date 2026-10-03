"use client";

import { useActionState, useState } from "react";

import { decideKyc } from "@/lib/actions";
import { kycNeedsReason } from "@/lib/rules";
import { Card, ErrorPanel } from "./ui";

const DECISIONS = [
  { value: "approved", label: "Approve", hint: "They can start accepting offers." },
  { value: "rejected", label: "Reject", hint: "They cannot work. The reason is shown to them." },
  { value: "suspended", label: "Suspend", hint: "Stops work now, reversible." },
  { value: "pending", label: "Back to pending", hint: "Undoes a decision made in error." },
];

/**
 * Deciding whether somebody may earn.
 *
 * The reason is required for everything except an approval, because every
 * other decision is one the driver has to be told about and the backend
 * refuses a bare refusal. The decision is not applied optimistically: the page
 * re-reads the driver from the API, so what is on screen afterwards is what
 * was actually recorded.
 */
export function KycDecision({ driverId, current }: { driverId: string; current: string }) {
  const [state, submit, pending] = useActionState(decideKyc, null);
  const [decision, setDecision] = useState("approved");

  const chosen = DECISIONS.find((option) => option.value === decision);

  return (
    <Card title="Verification decision">
      <p className="text-sm text-black/60">
        Currently <span className="font-medium">{current}</span>.
      </p>

      <form action={submit} className="mt-3 space-y-3">
        <input type="hidden" name="driver" value={driverId} />

        <div>
          <label htmlFor="decision" className="block text-sm font-medium">
            Decision
          </label>
          <select
            id="decision"
            name="decision"
            value={decision}
            onChange={(event) => setDecision(event.target.value)}
            className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-2 text-sm"
          >
            {DECISIONS.map((option) => (
              <option key={option.value} value={option.value}>
                {option.label}
              </option>
            ))}
          </select>
          {chosen && <p className="mt-1 text-xs text-black/50">{chosen.hint}</p>}
        </div>

        <div>
          <label htmlFor="reason" className="block text-sm font-medium">
            Reason {kycNeedsReason(decision) ? null : <span className="text-black/50">(optional)</span>}
          </label>
          <input
            id="reason"
            name="reason"
            required={kycNeedsReason(decision)}
            placeholder="Shown to the driver and kept in the audit trail"
            className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-2 text-sm"
          />
        </div>

        {state && !state.ok && <ErrorPanel title="Not recorded" detail={state.message} />}
        {state?.ok && (
          <p role="status" className="text-sm font-medium text-emerald-800">
            {state.message}
          </p>
        )}

        <button
          type="submit"
          disabled={pending}
          className="rounded-xl bg-ink px-4 py-2 text-sm font-semibold text-white disabled:opacity-60"
        >
          {pending ? "Recording…" : "Record decision"}
        </button>
      </form>
    </Card>
  );
}
