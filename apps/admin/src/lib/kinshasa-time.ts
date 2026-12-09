/**
 * Promotion times are typed and shown in Kinshasa time (UTC+1, no daylight
 * saving), whatever zone the administrator's computer or the server is in
 * (audits AP-15, G-164).
 *
 * Kept free of server-only imports so both the forms (to fill the boxes) and
 * the server actions (to read them back) use the same two functions, and so
 * the rule can be tested on its own.
 */

const KINSHASA_OFFSET_MS = 60 * 60 * 1000;

/**
 * An instant as the value of a datetime-local box, in Kinshasa time.
 */
export function toKinshasaInput(iso: string | null | undefined): string {
  if (!iso) return "";
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return "";
  return new Date(date.getTime() + KINSHASA_OFFSET_MS).toISOString().slice(0, 16);
}

/**
 * The value of a datetime-local box, read as Kinshasa time, as a UTC instant.
 * The server runs on UTC, so "10:00" used to start at 11:00 in Kinshasa.
 * Null for something that is not a date (audit NF-146).
 */
export function fromKinshasaInput(local: string): string | null {
  if (!/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2})?$/.test(local)) return null;
  const date = new Date(`${local.length === 16 ? `${local}:00` : local}+01:00`);
  return Number.isNaN(date.getTime()) ? null : date.toISOString();
}

/**
 * Whether a box still shows the time it was filled with (G-164).
 *
 * The box holds minutes only, so sending an untouched start back moved a
 * promotion that began at 10:00:45 to 10:00:00 every time only its priority
 * was changed. An untouched box is therefore not sent at all.
 */
export function unchangedFromInput(local: string, originalIso: string | null | undefined): boolean {
  return local === toKinshasaInput(originalIso);
}
