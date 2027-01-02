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

  // Dollars keep their cents; $12.99 used to show as $12 (audit NF-138).
  if (currency === "USD") {
    const cents = String(Math.abs(centimes) % 100).padStart(2, "0");
    return `$${digits}.${cents}`;
  }

  return `${digits} FC`;
}

/** A currency as people in Kinshasa write it: francs are "FC", never "CDF". */
export function currencyName(currency: string | null | undefined): string {
  return !currency || currency === "CDF" ? "FC" : currency;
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

/**
 * A wait in plain words (staging report bug 6): "45 min", "3 h 5 min",
 * "7 d 20 h". The console used to say "11318 min past the arrival time"
 * for an order stuck since five days earlier.
 */
export function waitLength(minutes: number, locale: Locale = "fr"): string {
  const total = Math.max(0, Math.round(minutes));
  const days = Math.floor(total / 1440);
  const hours = Math.floor((total % 1440) / 60);
  const mins = total % 60;
  const d = locale === "en" ? "d" : "j";

  if (days > 0) return hours > 0 ? `${days} ${d} ${hours} h` : `${days} ${d}`;
  if (hours > 0) return mins > 0 ? `${hours} h ${mins} min` : `${hours} h`;
  return `${mins} min`;
}

/**
 * Francs in a figure card, short enough to sit beside its small line:
 * "10,5 M FC" or "1,04 M FC" (three figures) from a million francs up, the full amount below that.
 */
export function shortMoney(centimes: number, currency: string = "CDF", locale: Locale = "fr"): string {
  // "+ 0" turns a negative zero into 0, so nothing ever shows "-0 FC".
  const whole = Math.trunc(centimes / 100) + 0;
  if (currency === "USD" || Math.abs(whole) < 1_000_000) return money(centimes, currency);
  return `${new Intl.NumberFormat(INTL[locale], { maximumSignificantDigits: 3 }).format(whole / 1_000_000)} M FC`;
}
