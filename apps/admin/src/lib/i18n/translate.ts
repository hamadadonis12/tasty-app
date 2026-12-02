/**
 * Looking a sentence up in the active language.
 *
 * Kept free of Next.js imports so it can be unit-tested with plain Node.
 */
import type { Locale } from "../format";
// The .ts extension is for Node's test runner, which resolves no other way.
import { en, fr, type MessageKey } from "./messages.ts";

export type { Locale, MessageKey };

export const LOCALES: Locale[] = ["fr", "en"];

const DICTIONARIES = { fr, en } as const;

const PLURAL_RULES = {
  fr: new Intl.PluralRules("fr-FR"),
  en: new Intl.PluralRules("en-GB"),
} as const;

/**
 * `{name}` placeholders, filled from `vars`. Unknown ones are left visible.
 *
 * A message with two forms, "one|other", picks by `vars.count` using the
 * language's own rule - French counts zero as singular ("0 article"),
 * English does not ("0 items") - instead of tacking an "s" on in code.
 */
export function translate(
  locale: Locale,
  key: MessageKey,
  vars: Record<string, string | number> = {},
): string {
  // An unknown key shows itself rather than crashing the page.
  let template: string = DICTIONARIES[locale][key] ?? en[key] ?? String(key);

  if (template.includes("|")) {
    const [one, other] = template.split("|");
    const count = Number(vars.count ?? 0);
    template = PLURAL_RULES[locale].select(count) === "one" ? one : other;
  }

  return template.replace(/\{(\w+)\}/g, (whole, name: string) =>
    name in vars ? String(vars[name]) : whole,
  );
}

export type Translator = (key: MessageKey, vars?: Record<string, string | number>) => string;

export function translatorFor(locale: Locale): Translator {
  return (key, vars) => translate(locale, key, vars);
}

/**
 * The language to use: the person's stored choice, else their browser's.
 * French unless English is clearly asked for - the portals' users are in
 * Kinshasa.
 */
export function pickLocale(stored: string | undefined, acceptLanguage: string | null): Locale {
  if (stored === "fr" || stored === "en") return stored;

  const first = (acceptLanguage ?? "").split(",")[0]?.trim().toLowerCase() ?? "";

  return first.startsWith("en") ? "en" : "fr";
}
