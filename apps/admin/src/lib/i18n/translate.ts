/**
 * Looking a sentence up in the active language.
 *
 * Kept free of Next.js imports so it can be unit-tested with plain Node.
 */
import type { Locale } from "../format";
// The .ts extension is for Node's test runner, which resolves no other way.
import { en, fr, ln, lua, sw, type MessageKey } from "./messages.ts";

export type { Locale, MessageKey };

export const LOCALES: Locale[] = ["fr", "en", "ln", "sw", "lua"];

/** How each language names itself, which is how a language list should read. */
export const LOCALE_NAMES: Record<Locale, string> = { fr: "Français", en: "English", ln: "Lingála", sw: "Kiswahili", lua: "Tshiluba" };

export function isLocale(value: unknown): value is Locale {
  return typeof value === "string" && (LOCALES as string[]).includes(value);
}

const DICTIONARIES = { fr, en, ln, sw, lua } as const;

const PLURAL_RULES = {
  fr: new Intl.PluralRules("fr-FR"),
  en: new Intl.PluralRules("en-GB"),
  // Lingala and Tshiluba count like French (0 and 1 are singular); Swahili like English.
  ln: new Intl.PluralRules("fr-FR"),
  sw: new Intl.PluralRules("sw"),
  lua: new Intl.PluralRules("fr-FR"),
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
  let template: string = DICTIONARIES[locale][key] ?? fr[key] ?? en[key] ?? String(key);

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
  if (isLocale(stored)) return stored;

  /*
   * Every language the browser lists, in its order of preference (audit
   * G-53): "ln, en;q=0.8" is an English reader whose first choice we do not
   * have, not a French one. The first we support wins; French otherwise.
   */
  const wanted = (acceptLanguage ?? "")
    .split(",")
    .map((part) => {
      const [tag, ...params] = part.trim().toLowerCase().split(";");
      const q = params.map((p) => p.trim()).find((p) => p.startsWith("q="));
      return { tag: tag.trim(), q: q ? Number(q.slice(2)) || 0 : 1 };
    })
    .filter((entry) => entry.tag !== "" && entry.q > 0)
    .sort((a, b) => b.q - a.q);

  for (const { tag } of wanted) {
    if (tag.startsWith("fr")) return "fr";
    if (tag.startsWith("en")) return "en";
    if (tag.startsWith("ln")) return "ln";
    if (tag.startsWith("sw")) return "sw";
    if (tag.startsWith("lua")) return "lua";
  }

  return "fr";
}
