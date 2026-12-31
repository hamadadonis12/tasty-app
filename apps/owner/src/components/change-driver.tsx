"use client";

import { useState, useTransition } from "react";

import { useT } from "@/components/i18n-provider";
import { Popover } from "@/components/menus";
import { askAnotherDriver } from "@/lib/actions";

const REASONS = ["late", "unreachable", "wrong_way", "behaviour", "other"] as const;

/**
 * "Change" beside the driver (portal redesign). The restaurant cannot pick
 * a driver itself: it tells TastyLife why, and operations sends another.
 */
export function ChangeDriver({ orderId }: { orderId: string }) {
  const t = useT();
  const [reason, setReason] = useState<(typeof REASONS)[number]>("late");
  const [note, setNote] = useState("");
  const [sent, setSent] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [pending, start] = useTransition();

  return (
    <Popover
      label={t("order.changeDriver")}
      align="right"
      width="w-72"
      boxClassName="relative"
      buttonClassName="inline-flex min-h-11 w-full items-center justify-center rounded-control bg-snow/10 px-3 text-sm font-bold text-snow hover:bg-snow/15"
      button={t("order.change")}
    >
      {(close) =>
        sent ? (
          <div className="p-2 text-sm">
            <p className="m-0 font-bold">{t("order.changeAsked")}</p>
            <p className="m-0 mt-1 text-ink-muted">{t("order.changeAskedDetail")}</p>
            <button type="button" onClick={close} className="btn-quiet h40 mt-3 w-full">
              {t("order.changeClose")}
            </button>
          </div>
        ) : (
          <form
            className="space-y-3 p-2 text-sm"
            onSubmit={(event) => {
              event.preventDefault();
              setError(null);
              start(async () => {
                const result = await askAnotherDriver(orderId, reason, note);
                if (result.ok) setSent(true);
                else setError(result.message ?? t("common.genericFailure"));
              });
            }}
          >
            <p className="m-0 font-bold">{t("order.changeDriver")}</p>
            <p className="m-0 text-xs text-ink-muted">{t("order.changeHelp")}</p>
            <label className="block">
              <span className="text-xs font-semibold text-ink-muted">{t("order.changeWhy")}</span>
              <select value={reason} onChange={(e) => setReason(e.target.value as (typeof REASONS)[number])} className="mt-1 w-full rounded-control border border-line-strong bg-surface px-3 py-2">
                {REASONS.map((r) => (
                  <option key={r} value={r}>
                    {t(`order.changeReason.${r}`)}
                  </option>
                ))}
              </select>
            </label>
            <label className="block">
              <span className="text-xs font-semibold text-ink-muted">{t("order.changeNote")}</span>
              <input value={note} onChange={(e) => setNote(e.target.value)} maxLength={300} className="mt-1 w-full rounded-control border border-line-strong bg-surface px-3 py-2" />
            </label>
            {error && <p role="alert" className="m-0 text-xs font-semibold text-danger">{error}</p>}
            <button type="submit" disabled={pending} className="inline-flex min-h-10 w-full items-center justify-center rounded-control bg-ink text-sm font-bold text-snow disabled:opacity-60">
              {t("order.changeSend")}
            </button>
          </form>
        )
      }
    </Popover>
  );
}
