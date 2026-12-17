"use client";

import { useSyncExternalStore } from "react";

import { THEME_KEY, readChoice, resolveTheme, type ThemeChoice } from "@/lib/theme";
import { useT } from "./i18n";

const CHOICES: ThemeChoice[] = ["light", "dark", "system"];

const listeners = new Set<() => void>();
function subscribe(listener: () => void) {
  listeners.add(listener);
  return () => listeners.delete(listener);
}
function read(): ThemeChoice {
  try {
    return readChoice(window.localStorage.getItem(THEME_KEY));
  } catch {
    return "light";
  }
}

/**
 * Light, dark, or the same as this computer (portal design 2027). Light
 * unless changed; remembered on this computer and applied at once.
 */
export function ThemeSwitch() {
  const t = useT();
  const choice = useSyncExternalStore(subscribe, read, () => "light" as const);

  const choose = (next: ThemeChoice) => {
    try {
      if (next === "light") window.localStorage.removeItem(THEME_KEY);
      else window.localStorage.setItem(THEME_KEY, next);
    } catch {
      // Private browsing: lasts until the page is reloaded.
    }
    const systemDark = window.matchMedia?.("(prefers-color-scheme: dark)").matches ?? false;
    document.documentElement.setAttribute("data-theme", resolveTheme(next, systemDark));
    listeners.forEach((listener) => listener());
  };

  return (
    <div role="radiogroup" aria-label={t("theme.label")} className="grid grid-cols-3 gap-1 rounded-[11px] bg-[var(--raised)] p-1">
      {CHOICES.map((value) => (
        <button
          key={value}
          type="button"
          role="radio"
          aria-checked={choice === value}
          onClick={() => choose(value)}
          className={`h-8 rounded-[8px] border-0 px-1 text-[12px] font-medium ${
            choice === value ? "bg-[var(--panel-solid)] text-strong shadow-sm" : "bg-transparent text-ink-2 hover:text-strong"
          }`}
        >
          {t(`theme.${value}`)}
        </button>
      ))}
    </div>
  );
}
