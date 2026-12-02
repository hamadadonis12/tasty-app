"use client";

import { useState, useTransition } from "react";

import { advanceOrder } from "@/lib/actions";
import { ErrorPanel } from "@/components/ui";
import { useT } from "@/components/i18n-provider";
import type { MessageKey } from "@/lib/i18n/translate";

const LABELS: Record<string, MessageKey> = {
  accepted: "stage.accepted",
  preparing: "stage.preparing",
  ready: "stage.ready",
  cancelled: "stage.cancelled",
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
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState<string | null>(null);

  if (stages.length === 0) return null;

  const label = (stage: string) => (LABELS[stage] ? t(LABELS[stage]) : stage);

  function move(stage: string) {
    let reason: string | undefined;

    if (stage === "cancelled") {
      // The customer is told why, so the API requires a reason.
      const answer = window.prompt(t("stage.cancelReasonPrompt"));
      if (answer === null || answer.trim() === "") return;
      reason = answer.trim();
    }

    setError(null);
    setDone(null);

    startTransition(async () => {
      const result = await advanceOrder(orderId, stage, reason);

      if (result.ok) {
        setDone(label(stage));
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
            {pending ? t("common.working") : label(stage)}
          </button>
        ))}
      </div>

      {done && (
        <p role="status" className="text-sm text-emerald-800">
          {t("stage.saved", { action: done })}
        </p>
      )}

      {error && <ErrorPanel title={t("stage.failed")} detail={error} />}
    </div>
  );
}
