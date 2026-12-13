"use client";

import { useState, useTransition } from "react";

import { advanceOrder } from "@/lib/actions";
import { useIntentKey } from "@/lib/intent-key";
import { ErrorPanel, FieldError } from "@/components/ui";
import { printIfAutoPrinting } from "@/components/print-ticket";
import { useT } from "@/components/i18n-provider";
import type { MessageKey } from "@/lib/i18n/translate";

/** The reasons the API accepts; the customer reads them translated. */
const CANCEL_REASONS = ["item_unavailable", "kitchen_closed", "too_busy", "customer_asked", "other"] as const;

const LABELS: Record<string, MessageKey> = {
  accepted: "stage.accepted",
  preparing: "stage.preparing",
  ready: "stage.ready",
  // Offered only for a pickup order: the customer collected it (G-131).
  delivered: "stage.collected",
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
export function StageActions({
  orderId,
  stages,
  branchId = null,
}: {
  orderId: string;
  stages: string[];
  /** The order's branch: accepting prints its ticket when automatic printing is on for it here. */
  branchId?: string | null;
}) {
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [done, setDone] = useState<string | null>(null);
  const [cancelling, setCancelling] = useState(false);
  const intent = useIntentKey();
  const [code, setCode] = useState<(typeof CANCEL_REASONS)[number]>(CANCEL_REASONS[0]);
  const [note, setNote] = useState("");
  const [noteMissing, setNoteMissing] = useState(false);
  // "Another reason" asks which, in a few words (staging report, P12); for
  // the listed reasons the note stays optional.
  const needsNote = code === "other";

  if (stages.length === 0) return null;

  const label = (stage: string) => (LABELS[stage] ? t(LABELS[stage]) : stage);

  function move(stage: string, cancel?: { code: string; note?: string }) {
    if (stage === "cancelled" && cancel === undefined) {
      // The customer is told why, so a reason is chosen first.
      setCancelling(true);
      return;
    }

    setError(null);
    setDone(null);
    setCancelling(false);

    startTransition(async () => {
      const result = await advanceOrder(orderId, stage, cancel, intent.key(JSON.stringify([stage, cancel ?? null])));

      if (result.ok) {
        intent.done();
        setDone(label(stage));
        // Kitchen ticket at the moment of accepting (restaurant portal, "Kitchen tickets").
        if (stage === "accepted") printIfAutoPrinting(orderId, branchId);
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
                : "bg-primary text-on-primary"
            }`}
          >
            {pending ? t("common.working") : label(stage)}
          </button>
        ))}
      </div>

      {cancelling && (
        <div className="space-y-2 rounded-xl border border-red-200 p-3">
          <label htmlFor={`cancel-${orderId}`} className="block text-sm font-medium">
            {t("stage.cancelWhy")}
          </label>
          <select
            id={`cancel-${orderId}`}
            value={code}
            onChange={(event) => setCode(event.target.value as (typeof CANCEL_REASONS)[number])}
            className="min-h-11 w-full rounded-xl border border-black/15 bg-white px-3 text-sm"
          >
            {CANCEL_REASONS.map((reason) => (
              <option key={reason} value={reason}>
                {t(`cancelReason.${reason}` as MessageKey)}
              </option>
            ))}
          </select>
          <label htmlFor={`cancel-note-${orderId}`} className={`block text-sm ${needsNote ? "font-medium" : ""}`}>
            {needsNote ? t("stage.cancelOtherNote") : t("stage.cancelNote")}
          </label>
          <input
            id={`cancel-note-${orderId}`}
            value={note}
            maxLength={500}
            required={needsNote}
            aria-invalid={noteMissing && needsNote ? true : undefined}
            aria-describedby={noteMissing && needsNote ? `cancel-note-${orderId}-error` : undefined}
            onChange={(event) => {
              setNote(event.target.value);
              setNoteMissing(false);
            }}
            className="min-h-11 w-full rounded-xl border border-black/15 bg-white px-3 text-sm"
          />
          <FieldError id={`cancel-note-${orderId}-error`} message={noteMissing && needsNote ? t("stage.cancelOtherMissing") : null} />
          <div className="flex gap-2">
            <button
              type="button"
              disabled={pending}
              onClick={() => {
                if (needsNote && note.trim().length < 3) {
                  setNoteMissing(true);
                  return;
                }
                move("cancelled", { code, note: note.trim() || undefined });
              }}
              className="min-h-11 rounded-xl bg-red-700 px-4 text-sm font-semibold text-white disabled:opacity-60"
            >
              {t("stage.cancelSubmit")}
            </button>
            <button
              type="button"
              onClick={() => setCancelling(false)}
              className="min-h-11 rounded-xl border border-black/15 px-4 text-sm"
            >
              {t("stage.cancelBack")}
            </button>
          </div>
        </div>
      )}

      {done && (
        <p role="status" className="text-sm text-emerald-800">
          {t("stage.saved", { action: done })}
        </p>
      )}

      {error && <ErrorPanel title={t("stage.failed")} detail={error} />}
    </div>
  );
}
