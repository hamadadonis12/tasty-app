"use client";

import { createContext, useContext, useMemo } from "react";

import { translator, type Locale, type Translate } from "@/lib/i18n/messages";

const LocaleContext = createContext<Locale>("fr");

/** Gives client components the reader's language, chosen on the server. */
export function I18nProvider({ locale, children }: { locale: Locale; children: React.ReactNode }) {
  return <LocaleContext.Provider value={locale}>{children}</LocaleContext.Provider>;
}

export function useLocale(): Locale {
  return useContext(LocaleContext);
}

export function useT(): Translate {
  const locale = useContext(LocaleContext);
  return useMemo(() => translator(locale), [locale]);
}
