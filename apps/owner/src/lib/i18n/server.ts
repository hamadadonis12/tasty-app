import { cookies, headers } from "next/headers";

import { pickLocale, translatorFor, type Locale, type Translator } from "./translate";

export const LOCALE_COOKIE = "tastylife_lang";

/** The language for this request: the person's own choice, else their browser's. */
export async function getLocale(): Promise<Locale> {
  const store = await cookies();
  const incoming = await headers();

  return pickLocale(store.get(LOCALE_COOKIE)?.value, incoming.get("accept-language"));
}

export async function getT(): Promise<Translator> {
  return translatorFor(await getLocale());
}
