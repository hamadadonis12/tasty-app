"use client";

import { useTransition } from "react";

import { useLocale, useT } from "@/components/i18n-provider";
import { chooseLocale } from "@/lib/locale-actions";

/** Français / English. Labelled in their own language, as language pickers should be. */
export function LanguageSwitcher() {
  const t = useT();
  const locale = useLocale();
  const [pending, startTransition] = useTransition();

  return (
    <label className="flex items-center gap-1 text-sm">
      <span className="sr-only">{t("shell.language")}</span>
      <select
        value={locale}
        disabled={pending}
        onChange={(event) => {
          const next = event.target.value;
          startTransition(() => chooseLocale(next));
        }}
        className="min-h-11 rounded-xl border border-black/15 bg-white px-2 text-sm disabled:opacity-60"
      >
        <option value="fr">Français</option>
        <option value="en">English</option>
      </select>
    </label>
  );
}
