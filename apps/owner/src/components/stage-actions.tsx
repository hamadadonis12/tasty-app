"use client";

import { useState, useTransition } from "react";

import { advanceOrder } from "@/lib/actions";
import { ErrorPanel } from "@/components/ui";

const LABELS: Record<string, string> = {
  accepted: "Accept order",
  preparing: "Start preparing",
  ready: "Mark ready for pickup",
  cancelled: "Cancel order",
};

/**
 * The stages this order may move to.
 *
 * The list comes from the backend with the order. Nothing here decides which
 * transitions exist or which belong to the kitchen - a portal that decided for
 * itself could let a branch mark food delivered that never left the counter.
 * An order with no allowed stages renders nothing at all.
 */
export function StageActions({ orderId, stages }: { orderId: string; stages: string[] }) {
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState<string | null>(null);

  if (stages.length === 0) return null;

  function move(stage: string) {
    if (stage === "cancelled" && !window.confirm("Cancel this order? The customer is told.")) {
      return;
    }

    setError(null);
    setDone(null);

    startTransition(async () => {
      const result = await advanceOrder(orderId, stage);

      if (result.ok) {
        setDone(LABELS[stage] ?? stage);
      } else {
        // Kept on screen beside the button. A toast that vanishes is how
        // somebody believes an order was accepted when it was not.
        setError(result.message);
      }
    });
  }

  return (
    <div className="space-y-2">
      <div className="flex flex-wrap gap-2">
        {stages.map((stage) => (
          <button
            key={stage}
            type="button"
            disabled={pending}
            onClick={() => move(stage)}
            className={`min-h-11 rounded-xl px-4 text-sm font-semibold disabled:opacity-60 ${
              stage === "cancelled"
                ? "border border-red-300 bg-white text-red-700"
                : "bg-ink text-white"
            }`}
          >
            {pending ? "Working…" : (LABELS[stage] ?? stage)}
          </button>
        ))}
      </div>

      {done && (
        <p role="status" className="text-sm text-emerald-800">
          {done} — saved.
        </p>
      )}

      {error && <ErrorPanel title="That did not save" detail={error} />}
    </div>
  );
}
