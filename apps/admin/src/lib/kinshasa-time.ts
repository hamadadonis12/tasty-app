/**
 * An instant as the value of a datetime-local box, in Kinshasa time (UTC+1,
 * no daylight saving) - the zone the promotion form is filled in.
 */
export function toKinshasaInput(iso: string | null): string {
  if (!iso) return "";
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return "";
  return new Date(date.getTime() + 60 * 60 * 1000).toISOString().slice(0, 16);
}
