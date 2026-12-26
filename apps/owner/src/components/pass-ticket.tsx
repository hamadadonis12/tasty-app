"use client";

import { useEffect, useState, useSyncExternalStore } from "react";

import { useT } from "@/components/i18n-provider";

/*
 * One clock for every ticket on the pass, ticking once a second while the
 * board is on screen, so forty timers are one interval.
 */
const listeners = new Set<() => void>();
let timer: number | undefined;
let nowSeconds = Math.floor(Date.now() / 1000);

function subscribe(listener: () => void) {
  listeners.add(listener);
  if (timer === undefined) {
    nowSeconds = Math.floor(Date.now() / 1000);
    timer = window.setInterval(() => {
      nowSeconds = Math.floor(Date.now() / 1000);
      listeners.forEach((l) => l());
    }, 1000);
  }
  return () => {
    listeners.delete(listener);
    if (listeners.size === 0 && timer !== undefined) {
      window.clearInterval(timer);
      timer = undefined;
    }
  };
}

export type Heat = "calm" | "warm" | "late";

/** How late a ticket is, from the minutes on its clock and the lane it is in. */
export function heat(lane: "new" | "preparing" | "ready" | "out", minutes: number, prepMinutes: number): Heat {
  if (lane === "new") return minutes >= 6 ? "late" : minutes >= 3 ? "warm" : "calm";
  if (lane === "preparing") return minutes >= prepMinutes ? "late" : minutes >= prepMinutes * 0.75 ? "warm" : "calm";
  if (lane === "ready") return minutes >= 15 ? "late" : minutes >= 8 ? "warm" : "calm";
  return "calm";
}

/**
 * "4:07", or "1:12:30" past the hour. From two hours on, a ticking clock
 * says nothing a cook can use, so it becomes "5 h", then "3 d" past two days
 * (the words come from the caller, in the reader's language).
 */
export function elapsed(
  seconds: number,
  long: { hours: (count: number) => string; days: (count: number) => string } = {
    hours: (count) => `${count} h`,
    days: (count) => `${count} d`,
  },
): string {
  const s = Math.max(0, seconds);
  if (s >= 48 * 3600) return long.days(Math.floor(s / 86400));
  if (s >= 2 * 3600) return long.hours(Math.floor(s / 3600));
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  const sec = String(s % 60).padStart(2, "0");
  return h > 0 ? `${h}:${String(m).padStart(2, "0")}:${sec}` : `${m}:${sec}`;
}

const HEAT_CLASS: Record<Heat, string> = {
  calm: "text-ink",
  warm: "text-warning",
  late: "text-danger",
};

/**
 * The big live timer on a ticket: how long since the moment that matters for
 * its lane (placed, accepted, ready). Amber as it gets long, tomato when late.
 * The server renders it with the time the page was made, so the first paint
 * already shows a number.
 */
export function TicketTimer({
  since,
  lane,
  prepMinutes,
  renderedAt,
  caption,
}: {
  since: string | null;
  lane: "new" | "preparing" | "ready" | "out";
  prepMinutes: number;
  /** Seconds since 1970 when the server rendered the board. */
  renderedAt: number;
  caption: string;
}) {
  const t = useT();
  const now = useSyncExternalStore(subscribe, () => nowSeconds, () => renderedAt);
  if (!since) return null;

  const seconds = now - Math.floor(new Date(since).getTime() / 1000);
  const level = heat(lane, Math.floor(seconds / 60), prepMinutes);

  return (
    <div className="text-right leading-none" data-heat={level}>
      <time
        dateTime={since}
        aria-label={t("pass.timerLabel", { caption, minutes: Math.max(0, Math.floor(seconds / 60)) })}
        className={`tl-display block text-[1.75rem] font-semibold ${HEAT_CLASS[level]}`}
      >
        {elapsed(seconds, {
          hours: (count) => t("pass.hoursShort", { count }),
          days: (count) => t("pass.daysShort", { count }),
        })}
      </time>
      <span className={`mt-1 block text-[0.75rem] font-medium ${level === "late" ? "text-danger" : "text-ink-subtle"}`}>
        {level === "late" ? t("pass.late") : caption}
      </span>
    </div>
  );
}

/**
 * "Ready by 16:05" on a cooking ticket, with the minutes left: amber in the
 * last five, tomato once past ("Late by 3 min"). The time is the kitchen's
 * own estimate, on the restaurant's clock.
 */
export function ReadyBy({ at, label, renderedAt }: { at: string; label: string; renderedAt: number }) {
  const t = useT();
  const now = useSyncExternalStore(subscribe, () => nowSeconds, () => renderedAt);
  const left = Math.ceil((Math.floor(new Date(at).getTime() / 1000) - now) / 60);
  // One bar, coloured by how much time is left: the eye finds the late ones first.
  const tone = left < 0 ? "bg-danger-soft text-danger" : left <= 5 ? "bg-warning-soft text-warning" : "bg-muted text-ink-muted";

  return (
    <p className={`mt-3 flex items-center justify-between gap-2 rounded-xl px-3 py-2 ${tone}`} data-ready-by={at}>
      <span className="text-sm font-bold text-ink">{t("pass.readyBy", { time: label })}</span>
      <span className="whitespace-nowrap text-xs font-bold">
        {left < 0 ? lateBy(-left, t) : t("pass.minutesLeft", { minutes: left })}
      </span>
    </p>
  );
}

/** "Late by 3 min", "Late by 2 h 13 min", "Late by 3 days". */
export function lateBy(minutes: number, t: ReturnType<typeof useT>): string {
  if (minutes >= 1440) return t("pass.lateByDays", { count: Math.floor(minutes / 1440) });
  if (minutes >= 60) return t("pass.lateByHours", { hours: Math.floor(minutes / 60), minutes: minutes % 60 });
  return t("pass.lateBy", { minutes });
}

/*
 * Which tickets the pass has already shown. A ticket that appears after the
 * board has first painted is new: it gets one saffron pulse. Nothing pulses
 * when the page loads.
 */
const shown = new Set<string>();
let painted = false;

export function ArrivingTicket({ id, pulse, children, className = "" }: { id: string; pulse: boolean; children: React.ReactNode; className?: string }) {
  const [arriving, setArriving] = useState(false);

  useEffect(() => {
    if (shown.has(id)) return;
    shown.add(id);
    // Set after mount on purpose: the server never knows what this screen has already shown.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    if (painted && pulse) setArriving(true);
  }, [id, pulse]);

  return (
    <div className={`${className} ${arriving ? "tl-arrive" : ""}`} onAnimationEnd={() => setArriving(false)}>
      {children}
    </div>
  );
}

/** Placed after the lanes: once its effect runs, every ticket after it counts as new. */
export function BoardPainted() {
  useEffect(() => {
    painted = true;
  }, []);
  return null;
}
