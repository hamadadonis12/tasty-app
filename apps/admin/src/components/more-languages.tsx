"use client";

import { useT } from "@/components/i18n-provider";
import { MORE_LANGUAGES } from "@/lib/more-languages";

type Fieldspec = { name: string; label: string; multiline?: boolean; maxLength?: number };

/**
 * The same text in Lingala, Swahili and Tshiluba, the other languages of the
 * apps. Optional: a reader whose language is left empty gets the French.
 * Folded away so the English and French stay the first thing on the form.
 *
 * Inputs are named `{field}_{language}{suffix}`, e.g. `title_sw` or
 * `title_sw_A` for campaign variant A.
 */
export function MoreLanguages({
  fields,
  record,
  suffix = "",
  className = "",
}: {
  fields: Fieldspec[];
  record?: Record<string, unknown> | null;
  suffix?: string;
  className?: string;
}) {
  const t = useT();
  const filled = MORE_LANGUAGES.filter((l) => fields.some((f) => String(record?.[`${f.name}_${l}`] ?? "").trim() !== "")).length;

  return (
    <details className={`rounded-lg border border-black/10 px-3 py-2 text-xs sm:col-span-2 ${className}`} data-testid="more-languages">
      <summary className="cursor-pointer select-none text-black/70">
        {t("moreLanguages.summary")} <span className="text-black/50">({t("moreLanguages.filled", { count: filled })})</span>
      </summary>
      <p className="mt-1 text-black/55">{t("moreLanguages.note")}</p>
      <div className="mt-2 grid gap-2 sm:grid-cols-3">
        {MORE_LANGUAGES.map((language) => (
          <fieldset key={language} className="flex flex-col gap-2">
            <legend className="font-medium text-black/70">{t(`moreLanguages.${language}`)}</legend>
            {fields.map((field) => {
              const name = `${field.name}_${language}${suffix}`;
              const value = String(record?.[`${field.name}_${language}`] ?? "");
              return (
                <label key={name} className="flex flex-col">
                  <span className="text-black/65">{field.label}</span>
                  {field.multiline ? (
                    <textarea name={name} defaultValue={value} rows={3} maxLength={field.maxLength} className="rounded-lg border border-black/20 px-2 py-1 text-sm" />
                  ) : (
                    <input name={name} defaultValue={value} maxLength={field.maxLength} className="rounded-lg border border-black/20 px-2 py-1 text-sm" />
                  )}
                </label>
              );
            })}
          </fieldset>
        ))}
      </div>
    </details>
  );
}
