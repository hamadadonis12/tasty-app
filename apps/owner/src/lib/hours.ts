import type { OpeningHour } from "./types";

/**
 * Opening hours as the editor works with them.
 *
 * A day can have several shifts (lunch and dinner), and the API stores one row
 * per shift. The earlier editor kept only the first row of each day, so saving
 * deleted every second shift (audit OP-05).
 */
export type Shift = OpeningHour & { key: string };

export type HoursProblem = { weekday: number; problem: "sameTime" | "overlap" | "incomplete" };

let counter = 0;
export const newKey = () => `s${++counter}`;

/** API rows → editor rows, sorted by day then opening time. */
export function toShifts(hours: OpeningHour[]): Shift[] {
  return [...hours]
    .map((h) => ({ weekday: h.weekday, opens_at: h.opens_at.slice(0, 5), closes_at: h.closes_at.slice(0, 5), key: newKey() }))
    .sort((a, b) => a.weekday - b.weekday || a.opens_at.localeCompare(b.opens_at));
}

/** Editor rows → what the API expects. Blank rows are dropped (a day with none is closed). */
export function toPayload(shifts: Shift[]): OpeningHour[] {
  return shifts
    .filter((s) => s.opens_at !== "" && s.closes_at !== "")
    .map(({ weekday, opens_at, closes_at }) => ({ weekday, opens_at, closes_at }))
    .sort((a, b) => a.weekday - b.weekday || a.opens_at.localeCompare(b.opens_at));
}

const minutes = (hhmm: string) => {
  const [h, m] = hhmm.split(":").map(Number);
  return h * 60 + m;
};

/**
 * Problems that would make the hours mean something other than what the owner
 * typed. A closing time before the opening time is allowed: it means the
 * shift runs past midnight.
 */
export function findProblems(shifts: Shift[]): HoursProblem[] {
  const problems: HoursProblem[] = [];

  for (let weekday = 0; weekday < 7; weekday++) {
    const day = shifts.filter((s) => s.weekday === weekday);

    if (day.some((s) => (s.opens_at === "") !== (s.closes_at === ""))) {
      problems.push({ weekday, problem: "incomplete" });
      continue;
    }

    const filled = day.filter((s) => s.opens_at !== "");

    if (filled.some((s) => s.opens_at === s.closes_at)) {
      problems.push({ weekday, problem: "sameTime" });
      continue;
    }

    // Same-day spans; a shift past midnight ends at 24:00 for this check.
    const spans = filled
      .map((s) => {
        const start = minutes(s.opens_at);
        const end = minutes(s.closes_at);
        return [start, end > start ? end : 24 * 60] as const;
      })
      .sort((a, b) => a[0] - b[0]);

    for (let i = 1; i < spans.length; i++) {
      if (spans[i][0] < spans[i - 1][1]) {
        problems.push({ weekday, problem: "overlap" });
        break;
      }
    }
  }

  return problems;
}
