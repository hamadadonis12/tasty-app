"use client";

import { useState, useTransition } from "react";

import { adjustOrder } from "@/lib/actions";
import { useIntentKey } from "@/lib/intent-key";
import { ErrorPanel } from "@/components/ui";
import { useT } from "@/components/i18n-provider";
import { SideSheet } from "@/components/side-sheet";
import type { MessageKey } from "@/lib/i18n/translate";

/** The reasons the API accepts. */
const REASONS = ["item_unavailable", "customer_asked", "other"] as const;

/**
 * Take an item off an order (audit G-131).
 *
 * For the kitchen that accepted an order and then ran out of something: the
 * rest of the order still goes out, the customer is told what came off and
 * pays less (or is owed a refund if they paid online). Taking everything off
 * is refused - that is a cancellation, with its own reason.
 */
export function AdjustOrder({
  orderId,
  lines,
}: {
  orderId: string;
  lines: { id: string; name: string; quantity: number }[];
}) {
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [open, setOpen] = useState(false);
  const [lineId, setLineId] = useState(lines[0]?.id ?? "");
  const [quantity, setQuantity] = useState(1);
  const [reason, setReason] = useState<(typeof REASONS)[number]>("item_unavailable");
  const [note, setNote] = useState("");
  const [error, setError] = useState<string | null>(null);
  const [asking, setAsking] = useState(false);
  const [done, setDone] = useState(false);
  const intent = useIntentKey();

  if (lines.length === 0) return null;

  const line = lines.find((l) => l.id === lineId) ?? lines[0];
  const max = line?.quantity ?? 1;

  function submit() {
    if (!line) return;
    // Asked on the page, not in the browser's pop-up (staging report, S12).
    if (!asking) {
      setAsking(true);
      return;
    }
    setAsking(false);

    setError(null);
    startTransition(async () => {
      const result = await adjustOrder(
        orderId,
        line.id,
        quantity,
        reason,
        note,
        intent.key(JSON.stringify([line.id, quantity, reason, note])),
      );

      if (result.ok) {
        intent.done();
        setOpen(false);
        setDone(true);
        setNote("");
        setQuantity(1);
      } else {
        setError(result.message);
      }
    });
  }

  // The button stays on the card; the form opens in a panel over the page
  // (it used to push the card open inline, under the items).
  return (
    <>
      <div className="space-y-2">
          {done && <p className="text-sm text-black/65">{t("adjust.done")}</p>}
          <button
            type="button"
            onClick={() => {
              setOpen(true);
              setDone(false);
            }}
            className="min-h-11 rounded-xl border border-black/15 bg-white px-4 text-sm font-medium"
          >
            {t("adjust.open")}
          </button>
        </div>
      <SideSheet open={open} title={t("adjust.open")} onClose={() => setOpen(false)}>
    <div className="space-y-3">
          <p className="text-sm text-black/65">{t("adjust.intro")}</p>
    
          <div className="flex flex-wrap items-end gap-3">
            <label className="text-sm">
              <span className="block font-medium">{t("adjust.item")}</span>
              <select
                value={line?.id}
                onChange={(event) => {
                  setLineId(event.target.value);
                  setQuantity(1);
                }}
                className="mt-1 min-h-11 rounded-xl border border-black/15 bg-white px-3"
              >
                {lines.map((l) => (
                  <option key={l.id} value={l.id}>
                    {l.quantity}× {l.name}
                  </option>
                ))}
              </select>
            </label>
    
            <label className="text-sm">
              <span className="block font-medium">{t("adjust.quantity")}</span>
              <input
                type="number"
                min={1}
                max={max}
                value={quantity}
                onChange={(event) => setQuantity(Math.max(1, Math.min(max, Number(event.target.value) || 1)))}
                className="mt-1 min-h-11 w-24 rounded-xl border border-black/15 bg-white px-3"
              />
            </label>
    
            <label className="text-sm">
              <span className="block font-medium">{t("adjust.reason")}</span>
              <select
                value={reason}
                onChange={(event) => setReason(event.target.value as (typeof REASONS)[number])}
                className="mt-1 min-h-11 rounded-xl border border-black/15 bg-white px-3"
              >
                {REASONS.map((r) => (
                  <option key={r} value={r}>
                    {t(`adjust.reason.${r}` as MessageKey)}
                  </option>
                ))}
              </select>
            </label>
          </div>
    
          <label className="block text-sm">
            <span className="font-medium">{t("adjust.note")}</span>
            <input
              value={note}
              maxLength={255}
              onChange={(event) => setNote(event.target.value)}
              className="mt-1 min-h-11 w-full rounded-xl border border-black/15 bg-white px-3"
            />
          </label>
    
          {asking && line && (
            <p role="alert" className="text-sm font-medium text-red-900">
              {t("adjust.confirm", { quantity, item: line.name })}
            </p>
          )}
          <div className="flex flex-wrap gap-2">
            <button
              type="button"
              disabled={pending}
              onClick={submit}
              className={`min-h-11 rounded-xl px-4 text-sm font-semibold disabled:opacity-60 ${asking ? "bg-red-700 text-white" : "bg-primary text-on-primary"}`}
            >
              {pending ? t("common.working") : asking ? t("adjust.confirmYes") : t("adjust.submit")}
            </button>
            <button
              type="button"
              disabled={pending}
              onClick={() => (asking ? setAsking(false) : setOpen(false))}
              className="min-h-11 rounded-xl border border-black/15 bg-white px-4 text-sm font-medium"
            >
              {t("common.cancel")}
            </button>
          </div>
    
          {error && <ErrorPanel title={t("adjust.failed")} detail={error} />}
        </div>
      </SideSheet>
    </>
  );
}
