"use client";

import { useEffect, useState, useTransition } from "react";
import { useRouter } from "next/navigation";

import { goBusy, pauseBranch, resumeBranch } from "@/lib/ops-actions";
import { endBusy } from "@/lib/actions";
import { clock, secondsLeft } from "@/lib/countdown";
import { useIntentKey } from "@/lib/intent-key";
import { zoneLabel } from "@/lib/format";
import type { BusyState, PauseState } from "@/lib/ops-types";
import { ErrorPanel, Pill } from "@/components/ui";
import { useT } from "@/components/i18n-provider";

/**
 * One tap in the middle of service (restaurant ops, item 2): busy +15, +30
 * or +45 minutes, or pause for 15, 30 or 60 minutes or the rest of the day.
 * Both end by themselves; the countdown shows when. Customers see "Busy
 * (+N min)" or "Paused, opens at ...".
 */
export function OpsControls({
  branchId,
  busy,
  pause,
  busyChoices,
  pauseChoices,
  timezone,
  locale,
}: {
  branchId: string;
  busy: BusyState | null;
  pause: PauseState | null;
  busyChoices: number[];
  pauseChoices: number[];
  timezone: string;
  locale: string;
}) {
  const t = useT();
  const router = useRouter();
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [now, setNow] = useState(() => Date.now());
  const intent = useIntentKey();

  // Ticks once a second while something is counting down, and reloads the
  // page when it runs out so the screen matches what customers see.
  const busyLeft = busy ? secondsLeft(busy.until, now) : null;
  const pauseLeft = pause ? secondsLeft(pause.until, now) : null;
  const counting = (busyLeft ?? 0) > 0 || (pauseLeft ?? 0) > 0;
  const ranOut = busyLeft === 0 || pauseLeft === 0;

  useEffect(() => {
    if (!counting) return;
    const timer = window.setInterval(() => setNow(Date.now()), 1000);
    return () => window.clearInterval(timer);
  }, [counting]);

  useEffect(() => {
    if (ranOut) router.refresh();
  }, [ranOut, router]);

  function act(action: () => Promise<{ ok: boolean; message: string | null }>) {
    setError(null);
    startTransition(async () => {
      const result = await action();
      if (result.ok) intent.done();
      else setError(result.message);
    });
  }

  const time = (iso: string | null) =>
    iso ? `${new Date(iso).toLocaleTimeString(locale, { hour: "2-digit", minute: "2-digit", timeZone: timezone })} ${zoneLabel(timezone)}` : "";

  const button =
    "min-h-11 rounded-xl border border-black/15 bg-white px-3 text-sm font-semibold disabled:opacity-50";

  return (
    <div className="space-y-4">
      <div role="status" aria-live="polite" className="flex flex-wrap items-center gap-2 text-sm">
        {pause ? (
          <>
            <Pill tone="bad">{t("ops.pausedPill")}</Pill>
            <span>
              {pause.until ? t("ops.pausedUntil", { time: time(pause.until) }) : t("ops.pausedNoEnd")}
            </span>
            {pauseLeft !== null && <span className="font-mono tabular-nums">{clock(pauseLeft)}</span>}
          </>
        ) : busy ? (
          <>
            <Pill tone="warn">{t("busy.on", { minutes: busy.extra_minutes })}</Pill>
            {busy.until && <span>{t("busy.until", { time: time(busy.until) })}</span>}
            {busyLeft !== null && <span className="font-mono tabular-nums">{clock(busyLeft)}</span>}
          </>
        ) : (
          <Pill tone="good">{t("ops.normal")}</Pill>
        )}
      </div>

      <div className="space-y-2">
        <p className="text-sm font-medium">{t("ops.busyHeading")}</p>
        <div className="flex flex-wrap gap-2">
          {busyChoices.map((minutes) => (
            <button
              key={minutes}
              type="button"
              disabled={pending}
              aria-pressed={busy?.extra_minutes === minutes}
              onClick={() => act(() => goBusy(branchId, minutes))}
              className={button}
            >
              {t("busy.plusMinutes", { minutes })}
            </button>
          ))}
          {busy && (
            <button type="button" disabled={pending} onClick={() => act(() => endBusy(branchId))} className={button}>
              {t("busy.end")}
            </button>
          )}
        </div>
        <p className="text-xs text-black/60">{t("ops.busyHint")}</p>
      </div>

      <div className="space-y-2">
        <p className="text-sm font-medium">{t("ops.pauseHeading")}</p>
        <div className="flex flex-wrap gap-2">
          {pauseChoices.map((minutes) => (
            <button
              key={minutes}
              type="button"
              disabled={pending}
              onClick={() => act(() => pauseBranch(branchId, minutes, intent.key(`pause-${minutes}`)))}
              className={button}
            >
              {t("ops.pauseFor", { minutes })}
            </button>
          ))}
          <button
            type="button"
            disabled={pending}
            onClick={() => act(() => pauseBranch(branchId, null, intent.key("pause-day")))}
            className={button}
          >
            {t("ops.pauseRestOfDay")}
          </button>
          {pause && (
            <button
              type="button"
              disabled={pending}
              onClick={() => act(() => resumeBranch(branchId))}
              className="min-h-11 rounded-xl bg-ink px-4 text-sm font-semibold text-white disabled:opacity-50"
            >
              {t("ops.resume")}
            </button>
          )}
        </div>
        <p className="text-xs text-black/60">{t("ops.pauseHint")}</p>
      </div>

      {error && <ErrorPanel title={t("ops.failed")} detail={error} />}
    </div>
  );
}
