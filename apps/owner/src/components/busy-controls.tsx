"use client";

import { useState, useTransition } from "react";

import { endBusy, setBusy } from "@/lib/actions";
import { ErrorPanel, Pill } from "@/components/ui";
import type { Busy } from "@/lib/types";
import { zoneLabel } from "@/lib/format";
import { useT } from "@/components/i18n-provider";

const EXTRA = [10, 20, 30, 45];
const FOR = [30, 60, 120];

/**
 * "We are busy, add 20 minutes" (audit G-131).
 *
 * Between open and closed: the kitchen keeps taking orders, customers are
 * shown the longer wait before they order, and dispatch sends drivers later.
 * It switches itself off at the chosen time, so a busy evening does not make
 * the next morning look slow.
 */
export function BusyControls({
  branchId,
  busy,
  preparationMinutes,
  locale,
}: {
  branchId: string;
  busy: Busy | null;
  preparationMinutes: number | null;
  locale: string;
}) {
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [extra, setExtra] = useState(20);
  const [duration, setDuration] = useState(60);

  function run(action: () => Promise<{ ok: boolean; message: string | null }>) {
    setError(null);
    startTransition(async () => {
      const result = await action();
      if (!result.ok) setError(result.message);
    });
  }

  const until = busy?.until
    ? `${new Date(busy.until).toLocaleTimeString(locale, { hour: "2-digit", minute: "2-digit", timeZone: "Africa/Kinshasa" })} ${zoneLabel("Africa/Kinshasa")}`
    : null;

  return (
    <div className="space-y-3">
      {busy ? (
        <div className="flex flex-wrap items-center gap-2 text-sm">
          <Pill tone="warn">{t("busy.on", { minutes: busy.extra_minutes })}</Pill>
          {until && <span>{t("busy.until", { time: until })}</span>}
          <button
            type="button"
            disabled={pending}
            onClick={() => run(() => endBusy(branchId))}
            className="min-h-11 rounded-xl border border-black/15 bg-white px-3 text-sm font-medium disabled:opacity-60"
          >
            {t("busy.end")}
          </button>
        </div>
      ) : (
        <p className="text-sm text-black/65">
          {preparationMinutes === null ? t("busy.off") : t("busy.offWithPrep", { minutes: preparationMinutes })}
        </p>
      )}

      <div className="flex flex-wrap items-end gap-3">
        <label className="text-sm">
          <span className="block font-medium">{t("busy.extra")}</span>
          <select
            value={extra}
            onChange={(event) => setExtra(Number(event.target.value))}
            className="mt-1 min-h-11 rounded-xl border border-black/15 bg-white px-3"
          >
            {EXTRA.map((minutes) => (
              <option key={minutes} value={minutes}>
                {t("busy.plusMinutes", { minutes })}
              </option>
            ))}
          </select>
        </label>

        <label className="text-sm">
          <span className="block font-medium">{t("busy.for")}</span>
          <select
            value={duration}
            onChange={(event) => setDuration(Number(event.target.value))}
            className="mt-1 min-h-11 rounded-xl border border-black/15 bg-white px-3"
          >
            {FOR.map((minutes) => (
              <option key={minutes} value={minutes}>
                {t("busy.forMinutes", { minutes })}
              </option>
            ))}
          </select>
        </label>

        <button
          type="button"
          disabled={pending}
          onClick={() => run(() => setBusy(branchId, extra, duration))}
          className="min-h-11 rounded-xl bg-primary px-4 text-sm font-semibold text-on-primary disabled:opacity-60"
        >
          {pending ? t("common.working") : busy ? t("busy.update") : t("busy.start")}
        </button>
      </div>

      {error && <ErrorPanel title={t("busy.failed")} detail={error} />}
    </div>
  );
}
