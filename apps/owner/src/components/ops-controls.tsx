"use client";

import { useEffect, useState, useTransition } from "react";
import { useRouter } from "next/navigation";

import { goBusy, pauseBranch, resumeBranch } from "@/lib/ops-actions";
import { endBusy } from "@/lib/actions";
import { clock, secondsLeft } from "@/lib/countdown";
import { useIntentKey } from "@/lib/intent-key";
import { zoneLabel } from "@/lib/format";
import type { BusyState, PauseState } from "@/lib/ops-types";
import { ErrorPanel } from "@/components/ui";
import { useT } from "@/components/i18n-provider";

/**
 * One tap in the middle of service (restaurant ops, item 2): busy +15, +30
 * or +45 minutes, or pause for 15, 30 or 60 minutes or the rest of the day.
 * Both end by themselves; the countdown shows when. Customers see "Busy
 * (+N min)" or "Paused, opens at ...".
 */
type Panel = "open" | "busy" | "pause";

export function OpsControls({
  branchId,
  busy,
  pause,
  busyChoices,
  pauseChoices,
  timezone,
  locale,
  busyMore = null,
  pauseMore = null,
}: {
  branchId: string;
  busy: BusyState | null;
  pause: PauseState | null;
  busyChoices: number[];
  pauseChoices: number[];
  timezone: string;
  locale: string;
  /** Finer busy controls (a custom time), under the Busy card. */
  busyMore?: React.ReactNode;
  /** Closing for a reason (the fryer is down), under the Pause card. */
  pauseMore?: React.ReactNode;
}) {
  const t = useT();
  const router = useRouter();
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [now, setNow] = useState(() => Date.now());
  const intent = useIntentKey();
  const [panel, setPanel] = useState<Panel | null>(null);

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
    "min-h-11 rounded-xl border border-line-strong bg-surface px-3 text-sm font-semibold hover:bg-muted disabled:opacity-50 aria-pressed:border-ink aria-pressed:bg-ink aria-pressed:text-surface";
  const state: Panel = pause ? "pause" : busy ? "busy" : "open";
  const shown = panel ?? state;

  const card = (key: Panel, overline: string, title: string, body: string, live?: string) => {
    const selected = state === key;
    const open = shown === key;
    return (
      <button
        type="button"
        aria-pressed={open}
        disabled={pending}
        onClick={() => {
          // Open is an action when busy or paused: back to normal.
          if (key === "open" && busy && !pause) act(() => endBusy(branchId));
          else if (key === "open" && pause) act(() => resumeBranch(branchId));
          setPanel(key);
        }}
        className={`flex min-h-[6.25rem] flex-col items-start rounded-panel border bg-surface p-5 text-left transition-shadow hover:shadow-[0_8px_24px_rgba(31,26,20,0.08)] ${
          selected ? "outline outline-2 -outline-offset-1 outline-success" : open ? "outline outline-2 -outline-offset-1 outline-ink" : ""
        }`}
      >
        <span className={`flex items-center gap-1.5 text-xs ${selected ? "font-bold text-success" : "text-ink-muted"}`}>
          {selected && <span aria-hidden="true" className="h-2 w-2 rounded-full bg-success" />}
          {selected ? (live ?? t("ops.selected")) : overline}
        </span>
        <span className="mt-1 text-xl font-extrabold text-ink">{title}</span>
        <span className="mt-0.5 text-sm text-ink-muted">{body}</span>
      </button>
    );
  };

  return (
    <div className="space-y-3">
      <div role="status" aria-live="polite" className="grid gap-3 md:grid-cols-3">
        {card("open", t("ops.cardOpenOver"), t("ops.cardOpen"), t("ops.cardOpenBody"))}
        {card(
          "busy",
          t("ops.cardBusyOver", { choices: busyChoices.join(" · ") }),
          t("ops.cardBusy"),
          busy ? t("ops.cardBusyOn", { minutes: busy.extra_minutes }) : t("ops.cardBusyBody"),
          busy ? `${t("busy.until", { time: time(busy.until) })}${busyLeft !== null ? ` · ${clock(busyLeft)}` : ""}` : undefined,
        )}
        {card(
          "pause",
          t("ops.cardPauseOver"),
          t("ops.cardPause"),
          t("ops.cardPauseBody"),
          pause ? `${pause.until ? t("ops.pausedUntil", { time: time(pause.until) }) : t("ops.pausedNoEnd")}${pauseLeft !== null ? ` · ${clock(pauseLeft)}` : ""}` : undefined,
        )}
      </div>

      {shown === "busy" && (
        <div className="space-y-2 rounded-panel border bg-surface p-5">
          <p className="text-sm font-bold">{t("ops.busyHeading")}</p>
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
          <p className="text-xs text-ink-muted">{t("ops.busyHint")}</p>
          {busyMore}
        </div>
      )}

      {shown === "pause" && (
        <div className="space-y-2 rounded-panel border bg-surface p-5">
          <p className="text-sm font-bold">{t("ops.pauseHeading")}</p>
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
                className="min-h-11 rounded-xl bg-primary px-4 text-sm font-semibold text-on-primary disabled:opacity-50"
              >
                {t("ops.resume")}
              </button>
            )}
          </div>
          <p className="text-xs text-ink-muted">{t("ops.pauseHint")}</p>
          {pauseMore}
        </div>
      )}

      {error && <ErrorPanel title={t("ops.failed")} detail={error} />}
    </div>
  );
}
