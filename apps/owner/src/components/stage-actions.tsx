"use client";

import { useState, useTransition } from "react";

import { advanceOrder } from "@/lib/actions";
import { useIntentKey } from "@/lib/intent-key";
import { ErrorPanel, FieldError } from "@/components/ui";
import { printIfAutoPrinting } from "@/components/print-ticket";
import { Popover } from "@/components/menus";
import { useT } from "@/components/i18n-provider";
import { SideSheet } from "@/components/side-sheet";
import type { MessageKey } from "@/lib/i18n/translate";

/** The reasons the API accepts; the customer reads them translated. */
const CANCEL_REASONS = ["item_unavailable", "kitchen_closed", "too_busy", "customer_asked", "other"] as const;

/** A line under a reason when there is a better way out (agreed design). */
const CANCEL_HINTS: Partial<Record<(typeof CANCEL_REASONS)[number], MessageKey>> = {
  item_unavailable: "stage.hintSwap",
  too_busy: "stage.hintBusy",
};

const LABELS: Record<string, MessageKey> = {
  accepted: "stage.accepted",
  preparing: "stage.preparing",
  ready: "stage.ready",
  // Offered only for a pickup order: the customer collected it (G-131).
  delivered: "stage.collected",
  cancelled: "stage.cancelled",
};

/** The ticket's shorter words for the same steps. */
const TICKET_LABELS: Record<string, MessageKey> = {
  preparing: "pass.startCooking",
  ready: "pass.markReady",
  delivered: "pass.collected",
};

/** The prep-time stepper's range and step on a New ticket. */
const PREP_MIN = 5;
const PREP_MAX = 120;
const PREP_STEP = 5;

/**
 * The stages this order may move to.
 *
 * The list comes from the backend with the order. Nothing here decides which
 * transitions exist or which belong to the kitchen - a portal that decided for
 * itself could let a branch mark food delivered that never left the counter.
 * An order with no allowed stages renders nothing at all.
 *
 * Two layouts. On the order's own page every stage is a button. On a ticket
 * on the pass (`layout="ticket"`) the next step is one full-width button, the
 * other stages (and cancelling) are under "More", and a New ticket has a
 * stepper for the preparation time it is accepted with.
 */
export function StageActions({
  orderId,
  stages,
  branchId = null,
  layout = "page",
  preparationMinutes = 15,
  suggested = false,
  show = "all",
}: {
  orderId: string;
  stages: string[];
  /** The order's branch: accepting prints its ticket when automatic printing is on for it here. */
  branchId?: string | null;
  layout?: "page" | "ticket";
  /** Where the ticket's stepper starts: the suggested time, else the branch's usual one. */
  preparationMinutes?: number;
  /** The start is a suggestion from this branch's recent similar orders: said under the stepper. */
  suggested?: boolean;
  /** On the order page the next steps sit in the header and Cancel in the timing card. */
  show?: "all" | "forward" | "cancel";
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
  // A suggestion is offered to the minute; the buttons then move by five.
  const [prep, setPrep] = useState(() =>
    suggested ? Math.min(PREP_MAX, Math.max(PREP_MIN, Math.round(preparationMinutes))) : clampPrep(preparationMinutes),
  );
  // "Another reason" asks which, in a few words (staging report, P12); for
  // the listed reasons the note stays optional.
  const needsNote = code === "other";

  if (stages.length === 0) return null;

  const label = (stage: string) => (LABELS[stage] ? t(LABELS[stage]) : stage);
  const ticketLabel = (stage: string) =>
    stage === "accepted" ? t("pass.accept", { minutes: prep }) : TICKET_LABELS[stage] ? t(TICKET_LABELS[stage]) : label(stage);

  function move(stage: string, cancel?: { code: string; note?: string }) {
    if (stage === "cancelled" && cancel === undefined) {
      // The customer is told why, so a reason is chosen first.
      setCancelling(true);
      return;
    }

    setError(null);
    setDone(null);
    setCancelling(false);
    const minutes = layout === "ticket" && stage === "accepted" ? prep : undefined;

    startTransition(async () => {
      const result = await advanceOrder(orderId, stage, cancel, intent.key(JSON.stringify([stage, cancel ?? null, minutes ?? null])), minutes);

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

  const forward = stages.filter((stage) => stage !== "cancelled");
  const canCancel = stages.includes("cancelled");

  // Cancelling is its own panel over the page (it was squeezed into the
  // timing card), and says plainly who pays the refund: the restaurant.
  const cancelForm = (
    <SideSheet open={cancelling} title={t("order.cancelOrder")} detail={t("stage.cancelPanelDetail")} onClose={() => setCancelling(false)}>
    <div className="space-y-4">
      <fieldset>
        <legend className="mb-2 text-sm font-bold">{t("stage.cancelWhy")}</legend>
        <div className="grid gap-2 sm:grid-cols-2">
          {CANCEL_REASONS.map((reason) => (
            <label
              key={reason}
              className={`flex min-h-14 cursor-pointer flex-col justify-center rounded-xl border bg-surface px-3 py-2 focus-within:outline focus-within:outline-2 focus-within:outline-ink ${
                code === reason ? "border-2 border-ink" : "border-line-strong hover:bg-muted"
              }`}
            >
              <input
                type="radio"
                name={`cancel-${orderId}`}
                value={reason}
                checked={code === reason}
                onChange={() => setCode(reason)}
                className="sr-only"
              />
              <span className="text-sm font-bold text-ink">{t(`cancelReason.${reason}` as MessageKey)}</span>
              {CANCEL_HINTS[reason] && <span className="text-xs text-ink-muted">{t(CANCEL_HINTS[reason]!)}</span>}
            </label>
          ))}
        </div>
      </fieldset>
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
        className="min-h-10 w-full rounded-control border px-3 text-sm"
      />
      <FieldError id={`cancel-note-${orderId}-error`} message={noteMissing && needsNote ? t("stage.cancelOtherMissing") : null} />
      <div className="rounded-xl border border-line bg-muted/40 p-3 text-sm">
        <p className="font-bold text-ink">{t("stage.cancelWhatHappens")}</p>
        <ul className="mt-1 list-disc space-y-0.5 pl-5 text-ink-muted">
          <li>{t("stage.cancelRefundCustomer")}</li>
          <li>{t("stage.cancelRefundRestaurant")}</li>
          <li>{t("stage.cancelDriverTold")}</li>
        </ul>
      </div>
      <div className="flex flex-wrap gap-2">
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
          className="min-h-11 flex-1 rounded-control bg-danger px-4 text-sm font-bold text-snow disabled:opacity-60"
        >
          {t("stage.cancelSubmit")}
        </button>
        <button
          type="button"
          onClick={() => setCancelling(false)}
          className="min-h-11 flex-1 rounded-control border border-line-strong bg-surface px-4 text-sm font-bold"
        >
          {t("stage.cancelBack")}
        </button>
      </div>
    </div>
    </SideSheet>
  );

  const feedback = (
    <>
      {done && (
        <p role="status" className="tl-saved rounded-control px-1 text-sm font-medium text-success">
          {t("stage.saved", { action: done })}
        </p>
      )}
      {error && <ErrorPanel title={t("stage.failed")} detail={error} />}
    </>
  );

  if (layout === "ticket") {
    const [next, ...others] = forward;
    const more = [...others, ...(canCancel ? ["cancelled"] : [])];

    return (
      <div className="space-y-2">
        {next === "accepted" && (
          <div className="flex items-center justify-between gap-2">
            <span id={`prep-${orderId}`} className="text-sm text-ink-muted">
              {t("pass.readyIn")}
            </span>
            <div role="group" aria-labelledby={`prep-${orderId}`} className="inline-flex items-center rounded-control border border-line-strong">
              <button
                type="button"
                aria-label={t("pass.lessTime")}
                disabled={pending || prep <= PREP_MIN}
                onClick={() => setPrep((m) => clampPrep(m - PREP_STEP))}
                className="inline-flex h-10 w-10 items-center justify-center text-lg font-medium text-ink hover:bg-muted disabled:opacity-40"
              >
                −
              </button>
              <output aria-live="polite" className="min-w-[4.5rem] border-x border-line-strong px-2 text-center text-[0.9375rem] font-semibold tabular-nums leading-10">
                {t("pass.minutes", { minutes: prep })}
              </output>
              <button
                type="button"
                aria-label={t("pass.moreTime")}
                disabled={pending || prep >= PREP_MAX}
                onClick={() => setPrep((m) => clampPrep(m + PREP_STEP))}
                className="inline-flex h-10 w-10 items-center justify-center text-lg font-medium text-ink hover:bg-muted disabled:opacity-40"
              >
                +
              </button>
            </div>
          </div>
        )}
        {next === "accepted" && suggested && (
          <p className="text-xs text-ink-subtle" data-suggested-prep>
            {t("pass.suggested")}
          </p>
        )}

        <div className="flex gap-2">
          {next ? (
            <button
              type="button"
              disabled={pending}
              onClick={() => move(next)}
              className={`inline-flex min-h-12 flex-1 items-center justify-center rounded-control px-4 text-[0.9375rem] font-bold disabled:opacity-60 ${
                next === "accepted" ? "bg-brand text-on-brand hover:bg-brand-hover" : "bg-primary text-on-primary hover:bg-primary-hover"
              }`}
            >
              {pending ? t("common.working") : ticketLabel(next)}
            </button>
          ) : (
            <span className="flex-1" />
          )}
          {more.length > 0 && (
            <Popover
              label={t("pass.moreActions")}
              width="w-64"
              buttonClassName="inline-flex min-h-11 min-w-11 items-center justify-center rounded-control border border-line-strong bg-surface px-3 text-sm font-medium text-ink hover:bg-muted"
              button={next ? <span aria-hidden="true" className="text-lg leading-none">⋯</span> : <span>{t("pass.moreActions")}</span>}
            >
              {(close) => (
                <ul className="space-y-0.5">
                  {more.map((stage) => (
                    <li key={stage}>
                      <button
                        type="button"
                        disabled={pending}
                        onClick={() => {
                          close();
                          move(stage);
                        }}
                        className={`flex min-h-10 w-full items-center rounded-control px-2 text-left text-sm font-medium hover:bg-muted ${
                          stage === "cancelled" ? "text-danger" : "text-ink"
                        }`}
                      >
                        {label(stage)}
                      </button>
                    </li>
                  ))}
                </ul>
              )}
            </Popover>
          )}
        </div>
        {cancelForm}
        {feedback}
      </div>
    );
  }

  const shown = show === "forward" ? forward : show === "cancel" ? (canCancel ? ["cancelled"] : []) : stages;
  if (shown.length === 0) return null;

  if (show === "cancel") {
    return (
      <div className="space-y-2">
        {!cancelling && (
          <button
            type="button"
            disabled={pending}
            onClick={() => move("cancelled")}
            className="min-h-11 w-full rounded-control border border-red-300 bg-danger-soft/60 px-4 text-sm font-bold text-danger hover:bg-danger-soft disabled:opacity-60"
          >
            {t("order.cancelOrder")}
          </button>
        )}
        {cancelForm}
        {feedback}
      </div>
    );
  }

  return (
    <div className={show === "forward" ? "flex flex-col items-end gap-2" : "space-y-2"}>
      <div className="flex flex-wrap gap-2">
        {shown.map((stage, index) => (
          <button
            key={stage}
            type="button"
            disabled={pending}
            onClick={() => move(stage)}
            className={`min-h-11 rounded-control px-5 text-sm font-bold disabled:opacity-60 ${
              stage === "cancelled"
                ? "border border-red-300 bg-surface text-danger hover:bg-danger-soft"
                : index === 0
                  ? "bg-primary text-on-primary hover:bg-primary-hover"
                  : "border border-line-strong bg-surface text-ink hover:bg-muted"
            }`}
          >
            {pending ? t("common.working") : label(stage)}
          </button>
        ))}
      </div>
      {cancelForm}
      {feedback}
    </div>
  );
}

function clampPrep(minutes: number): number {
  const rounded = Math.round(minutes / PREP_STEP) * PREP_STEP;
  return Math.min(PREP_MAX, Math.max(PREP_MIN, rounded || 15));
}
