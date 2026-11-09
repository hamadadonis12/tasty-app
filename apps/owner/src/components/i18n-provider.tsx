"use client";

import { createContext, useContext } from "react";

import { translatorFor, type Locale, type Translator } from "@/lib/i18n/translate";

const LocaleContext = createContext<Locale>("fr");

/**
 * The active language, handed from the server layout to client components.
 *
 * Only the two-letter code crosses the boundary; each client component builds
 * its translator from the dictionaries bundled with it, so no function has to
 * be serialised from server to client.
 */
export function I18nProvider({ locale, children }: { locale: Locale; children: React.ReactNode }) {
  return <LocaleContext.Provider value={locale}>{children}</LocaleContext.Provider>;
}

export function useLocale(): Locale {
  return useContext(LocaleContext);
}

export function useT(): Translator {
  return translatorFor(useContext(LocaleContext));
}
