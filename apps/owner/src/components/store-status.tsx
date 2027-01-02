"use client";

import { useEffect, useState, useTransition } from "react";
import { useRouter } from "next/navigation";

import { endBusy } from "@/lib/actions";
import { goBusy, pauseBranch, resumeBranch } from "@/lib/ops-actions";
import { clock, secondsLeft } from "@/lib/countdown";
import { useIntentKey } from "@/lib/intent-key";
import type { BusyState, PauseState } from "@/lib/ops-types";
import { Popover } from "@/components/menus";
import { ErrorPanel } from "@/components/ui";
import { useT } from "@/components/i18n-provider";

export type StoreState = "open" | "busy" | "paused" | "closed";

/** Which of the four states the branch is in. Paused wins over busy; outside opening hours is closed. */
export function storeState(isOpen: boolean, busy: BusyState | null, pause: PauseState | null): StoreState {
  if (pause) return "paused";
  if (!isOpen) return "closed";
  if (busy) return "busy";
  return "open";
}

const DOT: Record<StoreState, string> = {
  open: "bg-success",
  busy: "bg-warning",
  paused: "bg-danger",
  closed: "bg-ink-subtle",
};

/**
 * The store status: the first control in the top bar (portal design 2026).
 *
 * One button that says what customers see right now - Open, Busy (+N min),
 * Paused until ..., or Closed outside opening hours - and opens a small menu
 * to change it: busy +15/+30/+45, pause for a while or the rest of the day,
 * and back to normal. The same actions as the Hours page (restaurant ops,
 * item 2); busy and pause end by themselves, and the page refreshes when
 * they do so the button matches what customers see.
 */
export function StoreStatus({
  branchId,
  isOpen,
  busy,
  pause,
  busyChoices,
  pauseChoices,
  timezone,
  locale,
  canChange,
}: {
  branchId: string;
  isOpen: boolean;
  busy: BusyState | null;
  pause: PauseState | null;
  busyChoices: number[];
  pauseChoices: number[];
  timezone: string;
  locale: string;
  /** Without the hours permission the button only shows the state. */
  canChange: boolean;
}) {
  const t = useT();
  const router = useRouter();
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [now, setNow] = useState(() => Date.now());
  const intent = useIntentKey();

  const busyLeft = busy?.until ? secondsLeft(busy.until, now) : null;
  const pauseLeft = pause?.until ? secondsLeft(pause.until, now) : null;
  const counting = (busyLeft ?? 0) > 0 || (pauseLeft ?? 0) > 0;
  const ranOut = busyLeft === 0 || pauseLeft === 0;
  const left = pause ? pauseLeft : busyLeft;

  useEffect(() => {
    if (!counting) return;
    const timer = window.setInterval(() => setNow(Date.now()), 1000);
    return () => window.clearInterval(timer);
  }, [counting]);

  useEffect(() => {
    if (ranOut) router.refresh();
  }, [ranOut, router]);

  const state = storeState(isOpen, busy, pause);
  const time = (iso: string) =>
    new Date(iso).toLocaleTimeString(locale, { hour: "2-digit", minute: "2-digit", timeZone: timezone });

  const label = {
    open: t("status.open"),
    busy: t("status.busy", { minutes: busy?.extra_minutes ?? 0 }),
    paused: pause?.until ? t("status.pausedUntil", { time: time(pause.until) }) : t("status.paused"),
    closed: t("status.closed"),
  }[state];

  function act(action: () => Promise<{ ok: boolean; message: string | null }>, close: () => void) {
    setError(null);
    startTransition(async () => {
      const result = await action();
      if (result.ok) {
        intent.done();
        close();
        router.refresh();
      } else setError(result.message);
    });
  }

  const chip = (pressed: boolean) =>
    `inline-flex min-h-10 flex-1 items-center justify-center rounded-control border px-3 text-sm font-medium tabular-nums disabled:opacity-50 ${
      pressed ? "border-brand bg-brand-soft text-brand-text" : "border-line-strong bg-surface text-ink hover:bg-muted"
    }`;

  // The approved design: the state as a round pill, then "Pause or set busy".
  const pill = {
    open: "bg-success-soft text-success",
    busy: "bg-warning-soft text-warning",
    paused: "bg-danger-soft text-danger",
    closed: "bg-muted text-ink-muted",
  }[state];
  const button = (
    <>
      <span className={`inline-flex h-9 shrink-0 items-center gap-2 rounded-full px-3 text-xs font-bold ${pill}`}>
        <span aria-hidden="true" className={`h-2 w-2 shrink-0 rounded-full ${DOT[state]}`} />
        <span className="truncate">{label}</span>
      </span>
      {canChange && <span className="tl-btn-quiet max-lg:hidden">{state === "paused" || state === "busy" ? t("status.change.short") : t("status.pauseOrBusy")}</span>}
    </>
  );

  if (!canChange) {
    return (
      <span data-store-status className="inline-flex items-center gap-2" role="status">
        {button}
      </span>
    );
  }

  return (
    <div data-store-status className="min-w-0">
      <Popover
        label={t("status.change", { state: label })}
        align="left"
        width="w-[22rem]"
        buttonClassName="inline-flex max-w-full items-center gap-2"
        button={button}
      >
        {(close) => (
          <div className="space-y-4 p-2">
            <div role="status" aria-live="polite" className="text-sm">
              <p className="font-semibold text-ink">{t(`status.now.${state}`)}</p>
              <p className="mt-0.5 text-ink-muted">
                {state === "paused"
                  ? pause?.until
                    ? t("ops.pausedUntil", { time: time(pause.until) })
                    : t("ops.pausedNoEnd")
                  : state === "busy" && busy?.until
                    ? t("status.busyEnds", { time: time(busy.until) })
                    : state === "closed"
                      ? t("status.closedDetail")
                      : t("status.openDetail")}
                {left !== null && left > 0 && <span className="ml-1 tabular-nums">({clock(left)})</span>}
              </p>
            </div>

            {(state === "busy" || state === "paused") && (
              <button
                type="button"
                disabled={pending}
                onClick={() => act(() => (state === "paused" ? resumeBranch(branchId) : endBusy(branchId)), close)}
                className="inline-flex min-h-10 w-full items-center justify-center rounded-control bg-primary px-4 text-sm font-semibold text-on-primary disabled:opacity-50"
              >
                {state === "paused" ? t("ops.resume") : t("busy.end")}
              </button>
            )}

            {state !== "paused" && (
              <fieldset className="space-y-2">
                <legend className="text-sm font-medium text-ink">{t("status.busyHeading")}</legend>
                <div className="flex gap-2">
                  {busyChoices.map((minutes) => (
                    <button
                      key={minutes}
                      type="button"
                      disabled={pending}
                      aria-pressed={busy?.extra_minutes === minutes}
                      onClick={() => act(() => goBusy(branchId, minutes), close)}
                      className={chip(busy?.extra_minutes === minutes)}
                    >
                      {t("status.plus", { minutes })}
                    </button>
                  ))}
                </div>
                <p className="text-[0.8125rem] text-ink-subtle">{t("ops.busyHint")}</p>
              </fieldset>
            )}

            <fieldset className="space-y-2">
              <legend className="text-sm font-medium text-ink">{t("status.pauseHeading")}</legend>
              <div className="grid grid-cols-3 gap-2">
                {pauseChoices.map((minutes) => (
                  <button
                    key={minutes}
                    type="button"
                    disabled={pending}
                    onClick={() => act(() => pauseBranch(branchId, minutes, intent.key(`pause-${minutes}`)), close)}
                    className={chip(false)}
                  >
                    {t("status.minutes", { minutes })}
                  </button>
                ))}
              </div>
              <button
                type="button"
                disabled={pending}
                onClick={() => act(() => pauseBranch(branchId, null, intent.key("pause-day")), close)}
                className={`${chip(false)} w-full`}
              >
                {t("ops.pauseRestOfDay")}
              </button>
              <p className="text-[0.8125rem] text-ink-subtle">{t("ops.pauseHint")}</p>
            </fieldset>

            {error && <ErrorPanel title={t("ops.failed")} detail={error} />}
          </div>
        )}
      </Popover>
    </div>
  );
}
