"use client";

import { useTransition } from "react";

import { useLocale, useT } from "@/components/i18n-provider";
import { chooseLocale } from "@/lib/locale-actions";
import { LOCALES, LOCALE_NAMES } from "@/lib/i18n/translate";

/** The five languages, each labelled in its own words, as language pickers should be. */
export function LanguageSwitcher() {
  const t = useT();
  const locale = useLocale();
  const [pending, startTransition] = useTransition();

  return (
    <label className="flex items-center gap-2 text-sm">
      <span className="sr-only">{t("shell.language")}</span>
      <select
        value={locale}
        disabled={pending}
        onChange={(event) => {
          const next = event.target.value;
          startTransition(() => chooseLocale(next));
        }}
        className="min-h-10 w-full rounded-control border px-2 text-sm disabled:opacity-60"
      >
        {LOCALES.map((code) => (
          <option key={code} value={code}>
            {LOCALE_NAMES[code]}
          </option>
        ))}
      </select>
    </label>
  );
}
