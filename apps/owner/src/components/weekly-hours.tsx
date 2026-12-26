"use client";

import { useState } from "react";

import { useT } from "@/components/i18n-provider";
import type { MessageKey } from "@/lib/i18n/translate";
import type { OpeningHour } from "@/lib/types";

/** Minutes after midnight; "02:00" after a "23:00" start runs into the next day. */
function minutes(value: string): number {
  const [h, m] = value.split(":").map((n) => Number.parseInt(n, 10));
  return (h || 0) * 60 + (m || 0);
}

/**
 * The week at a glance (agreed design): one bar per day across the clock,
 * the hours written beside it, Closed in red. "Edit hours" swaps in the
 * editor, which keeps every rule it had (shifts, delivery and pickup apart).
 */
export function WeeklyHours({ hours, splitChannels, children }: { hours: OpeningHour[]; splitChannels: boolean; children: React.ReactNode }) {
  const t = useT();
  const [editing, setEditing] = useState(false);
  const day = 24 * 60;

  return (
    <section aria-labelledby="weekly-hours" className="rounded-panel border bg-surface p-5">
      <div className="mb-2 flex items-center justify-between gap-3">
        <h2 id="weekly-hours" className="text-[0.9375rem] font-extrabold text-ink">
          {t("hours.weekly")}
        </h2>
        <span className="text-sm text-ink-muted">{splitChannels ? t("hours.channelsApart") : t("hours.deliveryAndPickup")}</span>
      </div>

      {editing ? (
        <div className="space-y-4">
          {children}
          <button
            type="button"
            onClick={() => setEditing(false)}
            className="inline-flex min-h-10 items-center rounded-control border border-line-strong bg-surface px-4 text-sm font-bold text-ink hover:bg-muted"
          >
            {t("hours.doneEditing")}
          </button>
        </div>
      ) : (
        <>
          <ul className="divide-y divide-line">
            {[0, 1, 2, 3, 4, 5, 6].map((weekday) => {
              const shifts = hours.filter((h) => h.weekday === weekday).sort((a, b) => minutes(a.opens_at) - minutes(b.opens_at));
              return (
                <li key={weekday} className="grid grid-cols-[6.5rem_minmax(0,1fr)_8rem] items-center gap-4 py-2.5">
                  <span className="text-sm font-bold text-ink">{t(`weekday.${weekday}` as MessageKey)}</span>
                  <span aria-hidden="true" className="relative h-2 rounded-full bg-muted">
                    {shifts.map((s, i) => {
                      const start = minutes(s.opens_at);
                      let end = minutes(s.closes_at);
                      if (end <= start) end = day; // past midnight: to the end of the bar
                      return (
                        <span
                          key={i}
                          className="absolute inset-y-0 rounded-full bg-brand"
                          style={{ left: `${(start / day) * 100}%`, width: `${((end - start) / day) * 100}%` }}
                        />
                      );
                    })}
                  </span>
                  <span className={`text-sm tabular-nums ${shifts.length === 0 ? "font-bold text-danger" : "text-ink"}`}>
                    {shifts.length === 0 ? t("hours.closedDay") : shifts.map((s) => `${s.opens_at} – ${s.closes_at}`).join(", ")}
                  </span>
                </li>
              );
            })}
          </ul>
          <button
            type="button"
            onClick={() => setEditing(true)}
            className="mt-3 inline-flex min-h-10 items-center rounded-control border border-line-strong bg-surface px-4 text-sm font-bold text-ink hover:bg-muted"
          >
            {t("hours.editHours")}
          </button>
        </>
      )}
    </section>
  );
}
