/**
 * The countdown on busy mode and pauses (restaurant ops, item 2), worked out
 * from the end time the API sends, so a tab left open keeps the right time.
 * Kept free of React so it can be tested with plain Node.
 */

/** Seconds from now until `until` (ISO), never below zero; null without an end. */
export function secondsLeft(until: string | null, now: number = Date.now()): number | null {
  if (until === null) return null;
  const end = Date.parse(until);
  return Number.isNaN(end) ? null : Math.max(0, Math.round((end - now) / 1000));
}

/** "1:05:09", "12:04" or "0:42": hours only when there are some. */
export function clock(seconds: number): string {
  const s = Math.max(0, Math.floor(seconds));
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  const rest = String(s % 60).padStart(2, "0");
  return h > 0 ? `${h}:${String(m).padStart(2, "0")}:${rest}` : `${m}:${rest}`;
}
