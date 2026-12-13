/** Turning what the backend stores into what a kitchen reads. */

export type Locale = "fr" | "en";

/**
 * Every time is shown in Kinshasa's zone, wherever the portal happens to run.
 *
 * These are formatted on the Next.js server. Without a zone they came out in
 * the server's own - on the machine these were first run on, Asia/Beirut - so
 * an order placed at 11:40 in Kinshasa was shown as 13:40. A restaurant's day
 * runs on the restaurant's clock.
 */
export const BUSINESS_TIME_ZONE = "Africa/Kinshasa";

const INTL: Record<Locale, string> = { fr: "fr-FR", en: "en-GB" };

/** Francs, from the centimes the backend works in. Dollars when it says so. */
export function money(centimes: number, currency: string = "CDF"): string {
  const whole = Math.trunc(centimes / 100);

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

export function shortTime(iso: string | null | undefined, locale: Locale = "fr"): string {
  if (!iso) return "—";

  return new Date(iso).toLocaleTimeString(INTL[locale], {
    hour: "2-digit",
    minute: "2-digit",
    timeZone: BUSINESS_TIME_ZONE,
  });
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
export function ago(iso: string | null | undefined, locale: Locale = "fr"): string {
  if (!iso) return locale === "fr" ? "jamais" : "never";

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
  const d = locale === "fr" ? "j" : "d";

  if (days > 0) return hours > 0 ? `${days} ${d} ${hours} h` : `${days} ${d}`;
  if (hours > 0) return mins > 0 ? `${hours} h ${mins} min` : `${hours} h`;
  return `${mins} min`;
}
