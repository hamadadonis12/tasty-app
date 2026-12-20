/** The languages of the apps beside English and French. */
export const MORE_LANGUAGES = ["ln", "sw", "lua"] as const;

export type MoreLanguage = (typeof MORE_LANGUAGES)[number];

/**
 * The `{field}_{language}` values a form sent (MoreLanguages), for the API.
 * Only the inputs the form has are sent, so a form without them changes
 * nothing; an emptied one is sent as "" and stored empty (the reader then
 * gets French).
 */
export function moreLanguages(form: FormData, fields: readonly string[], suffix = ""): Record<string, string> {
  const out: Record<string, string> = {};
  for (const field of fields) {
    for (const language of MORE_LANGUAGES) {
      const input = `${field}_${language}${suffix}`;
      if (form.has(input)) out[`${field}_${language}`] = String(form.get(input) ?? "").trim();
    }
  }
  return out;
}

/** The optional `{field}_ln`, `{field}_sw` and `{field}_lua` an API record carries. */
export type MoreLanguageFields<F extends string> = { [K in `${F}_${MoreLanguage}`]?: string | null };
