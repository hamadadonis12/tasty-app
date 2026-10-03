"use client";

import { useState, useTransition } from "react";

import { closeBranch, endClosure } from "@/lib/actions";
import { ErrorPanel, Pill } from "@/components/ui";
import type { Closure } from "@/lib/types";

const DURATIONS = [30, 60, 120];

/**
 * Shutting the kitchen for a while.
 *
 * A temporary closure is the honest way to stop taking orders when the fryer
 * dies, rather than hiding every item one at a time. It carries a reason,
 * because the customer is told something and "unavailable" is not a reason.
 */
export function ClosureControls({
  branchId,
  closures,
}: {
  branchId: string;
  closures: Closure[];
}) {
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [reason, setReason] = useState("");

  const active = closures.filter((closure) => closure.active);

  function close(minutes: number) {
    if (reason.trim() === "") {
      setError("Say why you are closing. The customer is shown something.");
      return;
    }

    if (!window.confirm(`Stop taking orders for ${minutes} minutes?`)) return;

    setError(null);

    startTransition(async () => {
      const result = await closeBranch(branchId, reason.trim(), minutes);
      if (!result.ok) setError(result.message);
      else setReason("");
    });
  }

  return (
    <div className="space-y-3">
      {active.length > 0 && (
        <ul className="space-y-2">
          {active.map((closure) => (
            <li key={closure.id} className="flex flex-wrap items-center gap-2 text-sm">
              <Pill tone="warn">Closed</Pill>
              <span className="min-w-0 flex-1">{closure.reason ?? "No reason given"}</span>
              <button
                type="button"
                disabled={pending}
                onClick={() => {
                  if (!window.confirm("Start taking orders again?")) return;
                  startTransition(async () => {
                    const result = await endClosure(branchId, closure.id);
                    if (!result.ok) setError(result.message);
                  });
                }}
                className="min-h-11 rounded-xl border border-black/15 bg-white px-3 text-sm font-medium"
              >
                Reopen now
              </button>
            </li>
          ))}
        </ul>
      )}

      <label className="block text-sm">
        <span className="font-medium">Why are you closing?</span>
        <input
          value={reason}
          onChange={(event) => setReason(event.target.value)}
          placeholder="Fryer is down"
          className="mt-1 min-h-11 w-full rounded-xl border border-black/15 bg-white px-3 text-sm"
        />
      </label>

      <div className="flex flex-wrap gap-2">
        {DURATIONS.map((minutes) => (
          <button
            key={minutes}
            type="button"
            disabled={pending}
            onClick={() => close(minutes)}
            className="min-h-11 rounded-xl border border-black/15 bg-white px-4 text-sm font-medium disabled:opacity-60"
          >
            {pending ? "Working…" : `Close for ${minutes} min`}
          </button>
        ))}
      </div>

      {error && <ErrorPanel title="Could not change the closure" detail={error} />}
    </div>
  );
}
