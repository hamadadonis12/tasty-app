import { cookies, headers } from "next/headers";
import { cache } from "react";

import { pickLocale, translator, type Locale, type Translate } from "./messages";

export const LOCALE_COOKIE = "tastylife_fleet_locale";

/** The reader's language: their choice on this portal, else their browser's. */
export const getLocale = cache(async (): Promise<Locale> => {
  try {
    const store = await cookies();
    const incoming = await headers();
    return pickLocale(store.get(LOCALE_COOKIE)?.value, incoming.get("accept-language"));
  } catch {
    return "fr";
  }
});

export async function getT(): Promise<Translate> {
  return translator(await getLocale());
}
