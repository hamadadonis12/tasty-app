"use client";

import { useSyncExternalStore } from "react";

import { useT } from "@/components/i18n-provider";
import { THEME_KEY, readChoice, resolveTheme, type ThemeChoice } from "@/lib/theme";

const CHOICES: ThemeChoice[] = ["system", "light", "dark"];

// The stored choice, shared by every switcher on the page.
const listeners = new Set<() => void>();
function subscribe(listener: () => void) {
  listeners.add(listener);
  return () => listeners.delete(listener);
}
function read(): ThemeChoice {
  try {
    return readChoice(window.localStorage.getItem(THEME_KEY));
  } catch {
    // Storage blocked: stays on the computer's setting.
    return "system";
  }
}

/**
 * Light, dark, or the same as this computer, in the user menu. Remembered on
 * this computer; the page changes at once, without a reload.
 */
export function ThemeSwitcher() {
  const t = useT();
  const choice = useSyncExternalStore(subscribe, read, () => "system" as const);

  const choose = (next: ThemeChoice) => {
    try {
      if (next === "system") window.localStorage.removeItem(THEME_KEY);
      else window.localStorage.setItem(THEME_KEY, next);
    } catch {
      // Private browsing: lasts until the page is reloaded.
    }
    const systemDark = window.matchMedia?.("(prefers-color-scheme: dark)").matches ?? false;
    document.documentElement.setAttribute("data-theme", resolveTheme(next, systemDark));
    listeners.forEach((listener) => listener());
  };

  return (
    <fieldset className="text-sm">
      <legend className="mb-1 text-xs font-medium text-black/60">{t("theme.label")}</legend>
      <div role="radiogroup" aria-label={t("theme.label")} className="grid grid-cols-3 gap-1 rounded-lg bg-muted p-1">
        {CHOICES.map((value) => (
          <button
            key={value}
            type="button"
            role="radio"
            aria-checked={choice === value}
            onClick={() => choose(value)}
            className={`min-h-9 rounded-md px-2 text-xs font-medium ${
              choice === value ? "bg-surface text-ink shadow-sm ring-1 ring-line" : "text-black/60 hover:text-ink"
            }`}
          >
            {t(`theme.${value}`)}
          </button>
        ))}
      </div>
    </fieldset>
  );
}
