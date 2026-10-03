"use client";

import { useState, useTransition } from "react";

import { saveHours } from "@/lib/actions";
import { ErrorPanel } from "@/components/ui";
import { WEEKDAYS, type OpeningHour } from "@/lib/types";

/**
 * The week, behind one Save.
 *
 * Opening hours decide whether customers can order at all, so they are staged
 * rather than applied per keystroke - half an edit would close the branch in
 * the middle of service.
 */
export function HoursEditor({ branchId, hours }: { branchId: string; hours: OpeningHour[] }) {
  const [rows, setRows] = useState<OpeningHour[]>(
    WEEKDAYS.map((_, weekday) => {
      const existing = hours.find((h) => h.weekday === weekday);
      return existing ?? { weekday, opens_at: "", closes_at: "" };
    }),
  );

  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);

  const dirty = JSON.stringify(rows.filter((r) => r.opens_at)) !== JSON.stringify(hours);

  function update(weekday: number, field: "opens_at" | "closes_at", value: string) {
    setRows((current) =>
      current.map((row) => (row.weekday === weekday ? { ...row, [field]: value } : row)),
    );
    setSaved(false);
  }

  function save() {
    setError(null);
    setSaved(false);

    startTransition(async () => {
      // A day with no opening time is a closed day, not a blank row.
      const payload = rows.filter((row) => row.opens_at !== "" && row.closes_at !== "");
      const result = await saveHours(branchId, payload);

      if (result.ok) setSaved(true);
      else setError(result.message);
    });
  }

  return (
    <div data-unsaved={dirty ? "true" : "false"} className="space-y-3">
      <ul className="space-y-2">
        {rows.map((row) => (
          <li key={row.weekday} className="flex flex-wrap items-center gap-2">
            <span className="w-24 text-sm">{WEEKDAYS[row.weekday]}</span>
            <input
              type="time"
              aria-label={`${WEEKDAYS[row.weekday]} opens at`}
              value={row.opens_at}
              onChange={(event) => update(row.weekday, "opens_at", event.target.value)}
              className="min-h-11 rounded-xl border border-black/15 bg-white px-3 text-sm"
            />
            <span className="text-black/40">to</span>
            <input
              type="time"
              aria-label={`${WEEKDAYS[row.weekday]} closes at`}
              value={row.closes_at}
              onChange={(event) => update(row.weekday, "closes_at", event.target.value)}
              className="min-h-11 rounded-xl border border-black/15 bg-white px-3 text-sm"
            />
            {row.opens_at === "" && <span className="text-xs text-black/50">closed</span>}
          </li>
        ))}
      </ul>

      <div className="flex items-center gap-3">
        <button
          type="button"
          disabled={!dirty || pending}
          onClick={save}
          className="min-h-11 rounded-xl bg-ink px-4 text-sm font-semibold text-white disabled:opacity-40"
        >
          {pending ? "Saving…" : "Save hours"}
        </button>
        {saved && (
          <span role="status" className="text-sm text-emerald-800">
            Hours saved.
          </span>
        )}
      </div>

      {error && <ErrorPanel title="Hours did not save" detail={error} />}
    </div>
  );
}
