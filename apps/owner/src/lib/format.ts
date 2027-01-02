/** Turning what the backend stores into what a kitchen reads. */

export type Locale = "fr" | "en" | "ln" | "sw" | "lua";

/**
 * Every time is shown in Kinshasa's zone, wherever the portal happens to run.
 *
 * These are formatted on the Next.js server. Without a zone they came out in
 * the server's own - on the machine these were first run on, Asia/Beirut - so
 * an order placed at 11:40 in Kinshasa was shown as 13:40. A restaurant's day
 * runs on the restaurant's clock.
 */
export const BUSINESS_TIME_ZONE = "Africa/Kinshasa";

const INTL: Record<Locale, string> = { fr: "fr-FR", en: "en-GB", ln: "ln-CD", sw: "sw-CD", lua: "fr-FR" };

/** The language tag dates and numbers are written with for a portal language. */
export function intlTag(locale: Locale): string {
  return INTL[locale];
}

/** Francs, from the centimes the backend works in. Dollars when it says so. */
export function money(centimes: number, currency: string = "CDF"): string {
  // "+ 0" turns a negative zero into 0, so nothing ever shows "-0 FC".
  const whole = Math.trunc(centimes / 100) + 0;

  // Thin and non-breaking spaces from the locale are replaced with ordinary
  // ones, so the string is the same wherever it is compared or tested.
  const digits = whole.toLocaleString("fr-FR").replace(/ | /g, " ");

  // Dollars keep their cents (audit NF-138 / NF-127).
  if (currency === "USD") {
    const cents = String(Math.abs(centimes) % 100).padStart(2, "0");
    return `$${digits}.${cents}`;
  }

  return `${digits} FC`;
}

/**
 * The city named after a time, so nobody mistakes it for their own clock
 * (staging report, findings 10, P10, D15): "07:35 Kinshasa". The header
 * clock showed the viewer's time and every record Kinshasa time with no
 * label, so an application sent at 08:35 in Beirut read 07:35.
 */
export function zoneLabel(timeZone: string = BUSINESS_TIME_ZONE): string {
  return (timeZone.split("/").pop() ?? timeZone).replace(/_/g, " ");
}

/** "07:35 Kinshasa": a time in a city's zone, with the city named. */
export function cityTime(date: Date, locale: Locale = "fr", timeZone: string = BUSINESS_TIME_ZONE, seconds = false): string {
  const time = date.toLocaleTimeString(INTL[locale], {
    hour: "2-digit",
    minute: "2-digit",
    ...(seconds ? { second: "2-digit" as const } : {}),
    timeZone,
  });

  return `${time} ${zoneLabel(timeZone)}`;
}

/** The clock time alone, in the city's zone, for screens that already say where (an order's own page). */
export function clock(iso: string | null | undefined, locale: Locale = "fr"): string {
  if (!iso) return "—";

  return new Date(iso).toLocaleTimeString(INTL[locale], { hour: "2-digit", minute: "2-digit", timeZone: BUSINESS_TIME_ZONE });
}

export function shortTime(iso: string | null | undefined, locale: Locale = "fr"): string {
  if (!iso) return "—";

  return cityTime(new Date(iso), locale);
}

export function shortDateTime(iso: string | null | undefined, locale: Locale = "fr"): string {
  if (!iso) return "—";

  const date = new Date(iso).toLocaleDateString(INTL[locale], {
    day: "2-digit",
    month: "short",
    timeZone: BUSINESS_TIME_ZONE,
  });

  return `${date} ${shortTime(iso, locale)}`;
}

export function shortDate(iso: string | null | undefined, locale: Locale = "fr"): string {
  if (!iso) return "—";

  return new Date(iso).toLocaleDateString(INTL[locale], { timeZone: BUSINESS_TIME_ZONE });
}

/** "21 Dec": a period edge without the year, so a statement row stays one line. */
export function dayMonth(iso: string | null | undefined, locale: Locale = "fr"): string {
  if (!iso) return "—";

  return new Date(iso).toLocaleDateString(INTL[locale], { day: "numeric", month: "short", timeZone: BUSINESS_TIME_ZONE });
}

/** How long ago, for a freshness badge. */
const NEVER: Record<Locale, string> = { fr: "jamais", en: "never", ln: "soko moke te", sw: "kamwe", lua: "nansha kakese to" };

export function ago(iso: string | null | undefined, locale: Locale = "fr"): string {
  if (!iso) return NEVER[locale];

  const seconds = Math.max(0, Math.round((Date.now() - new Date(iso).getTime()) / 1000));
  const relative = new Intl.RelativeTimeFormat(INTL[locale], { numeric: "always", style: "narrow" });

  if (seconds < 60) return relative.format(-seconds, "second");
  if (seconds < 3600) return relative.format(-Math.round(seconds / 60), "minute");

  return relative.format(-Math.round(seconds / 3600), "hour");
}

/**
 * A calendar day from the API ("2026-11-30"), short, for a chart axis.
 *
 * The date is already a Kinshasa calendar day, so it is read at noon UTC and
 * formatted in UTC: no time zone can move it to the day before or after.
 */
export function dayLabel(date: string, locale: Locale = "fr"): string {
  return new Date(`${date}T12:00:00Z`).toLocaleDateString(INTL[locale], {
    day: "numeric",
    month: "short",
    timeZone: "UTC",
  });
}
