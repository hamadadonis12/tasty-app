"use server";

import { cookies } from "next/headers";
import { revalidatePath } from "next/cache";

import { LOCALE_COOKIE } from "./i18n/server";
import { isLocale } from "./i18n/translate";

/**
 * Remember the language chosen in the header.
 *
 * A year, because it is a preference rather than a session; not httpOnly-
 * sensitive, it holds two letters. Every page re-renders in the new language
 * and the API is asked in it from then on.
 */
export async function chooseLocale(locale: string): Promise<void> {
  if (!isLocale(locale)) return;

  const store = await cookies();
  store.set(LOCALE_COOKIE, locale, {
    httpOnly: true,
    sameSite: "lax",
    path: "/",
    maxAge: 60 * 60 * 24 * 365,
  });

  revalidatePath("/", "layout");
}
