"use client";

import { useState, useTransition } from "react";

import { closeBranch, endClosure } from "@/lib/actions";
import { useIntentKey } from "@/lib/intent-key";
import { ErrorPanel, Pill } from "@/components/ui";
import type { Closure } from "@/lib/types";
import { useT } from "@/components/i18n-provider";

const DURATIONS = [30, 60, 120];

/**
 * Shutting the kitchen for a while.
 *
 * A temporary closure is the honest way to stop taking orders when the fryer
 * dies, rather than hiding every item one at a time. Customers see the
 * restaurant as paused and when it opens again (customer UX P0-1); the reason
 * typed here stays with the restaurant and TastyLife staff, as it may be
 * internal.
 */
export function ClosureControls({
  branchId,
  closures,
}: {
  branchId: string;
  closures: Closure[];
}) {
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [reason, setReason] = useState("");

  const active = closures.filter((closure) => closure.active);
  const closing = useIntentKey();
  const reopening = useIntentKey();

  function close(minutes: number) {
    if (reason.trim() === "") {
      setError(t("closure.needReason"));
      return;
    }

    if (!window.confirm(t("closure.confirm", { minutes }))) return;

    setError(null);

    startTransition(async () => {
      const result = await closeBranch(branchId, reason.trim(), minutes, closing.key(`${minutes}|${reason.trim()}`));
      if (!result.ok) setError(result.message);
      else {
        setReason("");
        closing.done();
      }
    });
  }

  return (
    <div className="space-y-3">
      {active.length > 0 && (
        <ul className="space-y-2">
          {active.map((closure) => (
            <li key={closure.id} className="flex flex-wrap items-center gap-2 text-sm">
              <Pill tone="warn">{t("closure.closed")}</Pill>
              <span className="min-w-0 flex-1">{closure.reason ?? t("closure.noReason")}</span>
              <button
                type="button"
                disabled={pending}
                onClick={() => {
                  if (!window.confirm(t("closure.reopenConfirm"))) return;
                  startTransition(async () => {
                    const result = await endClosure(branchId, closure.id, reopening.key(closure.id));
                    if (!result.ok) setError(result.message);
                    else reopening.done();
                  });
                }}
                className="min-h-11 rounded-xl border border-black/15 bg-white px-3 text-sm font-medium"
              >
                {t("closure.reopen")}
              </button>
            </li>
          ))}
        </ul>
      )}

      <label className="block text-sm">
        <span className="font-medium">{t("closure.why")}</span>
        <input
          value={reason}
          onChange={(event) => setReason(event.target.value)}
          placeholder={t("closure.placeholder")}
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
            {pending ? t("common.working") : t("closure.closeFor", { minutes })}
          </button>
        ))}
      </div>

      {error && <ErrorPanel title={t("closure.failed")} detail={error} />}
    </div>
  );
}
