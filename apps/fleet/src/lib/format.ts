/**
 * Money and times the way people in Kinshasa read them: francs with a space
 * every three digits and "FC" after ("42 000 FC"), dollars as "$12.50", and
 * clock times in the fleet's city.
 */
export function money(minor: number, currency: string): string {
  const units = minor / 100;

  if (currency === "USD") {
    return `${units < 0 ? "-" : ""}$${Math.abs(units).toFixed(2)}`;
  }

  const whole = Math.round(Math.abs(units))
    .toString()
    .replace(/\B(?=(\d{3})+(?!\d))/g, " ");

  return `${units < 0 ? "-" : ""}${whole} ${currency === "CDF" ? "FC" : currency}`;
}

/** The language tag dates are written with for a portal language. */
export function intlTag(locale: string): string {
  return ({ fr: "fr-FR", en: "en-GB", ln: "ln-CD", sw: "sw-CD", lua: "fr-FR" } as Record<string, string>)[locale] ?? "fr-FR";
}

export function clock(iso: string | null | undefined, timeZone: string): string {
  if (!iso) return "";
  return new Intl.DateTimeFormat("en-GB", { hour: "2-digit", minute: "2-digit", hour12: false, timeZone }).format(new Date(iso));
}

export function shortDate(iso: string | null | undefined, locale: string, timeZone: string): string {
  if (!iso) return "";
  return new Intl.DateTimeFormat(intlTag(locale), { day: "numeric", month: "short", timeZone }).format(new Date(iso));
}

export function weekday(date: string, locale: string): string {
  return new Intl.DateTimeFormat(intlTag(locale), { weekday: "long", day: "numeric", month: "long", timeZone: "UTC" }).format(
    new Date(`${date}T12:00:00Z`),
  );
}

/** "14–20 Dec": a statement week. The end is a moment just before midnight, read on its own day. */
export function weekRange(startIso: string, endIso: string, locale: string, timeZone: string): string {
  const start = new Date(startIso);
  const end = new Date(new Date(endIso).getTime() - 3 * 3_600_000);
  const day = (d: Date) => new Intl.DateTimeFormat(intlTag(locale), { day: "numeric", timeZone }).format(d);
  const month = (d: Date) => new Intl.DateTimeFormat(intlTag(locale), { month: "short", timeZone }).format(d);
  return month(start) === month(end) ? `${day(start)}–${day(end)} ${month(end)}` : `${day(start)} ${month(start)} – ${day(end)} ${month(end)}`;
}

/** "Wed 24": the short day name and the day of the month. */
export function shortDay(date: string, locale: string): string {
  return new Intl.DateTimeFormat(intlTag(locale), { weekday: "short", day: "numeric", timeZone: "UTC" }).format(new Date(`${date}T12:00:00Z`));
}

/** "Wed": the short day name only. */
export function dayName(date: string, locale: string): string {
  return new Intl.DateTimeFormat(intlTag(locale), { weekday: "short", timeZone: "UTC" }).format(new Date(`${date}T12:00:00Z`));
}

/** "Patrick Mukendi" → "PM". */
export function initials(name: string | null | undefined): string {
  const parts = (name ?? "").trim().split(/\s+/).filter(Boolean);
  if (parts.length === 0) return "?";
  return ((parts[0]?.[0] ?? "") + (parts.length > 1 ? (parts[parts.length - 1]?.[0] ?? "") : "")).toUpperCase();
}

/** "19:00" for an hour of the day; 24 reads "24:00". */
export function hourLabel(hour: number): string {
  return `${String(Math.floor(hour)).padStart(2, "0")}:${String(Math.round((hour % 1) * 60)).padStart(2, "0")}`;
}

/**
 * The hours where the fleet is short, as runs of whole hours: [{from: 19,
 * to: 21, count: 6}] for "short of 6 drivers at 19:00 to 21:00". `count` is
 * the most drivers missing in the run.
 */
export function shortRuns(hours: { hour: number; short: number }[]): { from: number; to: number; count: number }[] {
  const runs: { from: number; to: number; count: number }[] = [];

  for (const h of hours) {
    if (h.short <= 0) continue;
    const last = runs[runs.length - 1];
    if (last && last.to === h.hour) {
      last.to = h.hour + 1;
      last.count = Math.max(last.count, h.short);
    } else {
      runs.push({ from: h.hour, to: h.hour + 1, count: h.short });
    }
  }

  return runs;
}

/** Text typed as an amount ("42 000", "42000,50") to minor units, or null. */
export function parseAmount(text: string): number | null {
  const cleaned = text.replace(/[\s ]/g, "").replace(",", ".");
  if (!/^\d+(\.\d{1,2})?$/.test(cleaned)) return null;
  const minor = Math.round(Number(cleaned) * 100);
  return minor > 0 ? minor : null;
}

/** Whole minutes from a moment until now. */
export function minutesSince(iso: string): number {
  return Math.round((Date.now() - new Date(iso).getTime()) / 60_000);
}
