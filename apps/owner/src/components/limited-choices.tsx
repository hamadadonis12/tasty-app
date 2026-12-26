"use client";

import { useState } from "react";

import { useT } from "@/components/i18n-provider";

/**
 * Tick boxes with a most-you-may-choose (staging report, S14): once the
 * limit is reached the other boxes are switched off and a line says why, so
 * a fourth cuisine cannot be ticked only for the server to refuse it.
 */
export function LimitedChoices({
  name,
  legend,
  max,
  options,
  tone = "brand",
}: {
  name: string;
  /** Cuisines in orange, tags in blue, as on the agreed design. */
  tone?: "brand" | "info";
  legend: string;
  max: number;
  options: { code: string; name: string; selected: boolean }[];
}) {
  const t = useT();
  const [chosen, setChosen] = useState<string[]>(options.filter((o) => o.selected).map((o) => o.code));
  const full = chosen.length >= max;
  const hintId = `${name}-limit`;

  return (
    <fieldset aria-describedby={hintId}>
      <legend className="text-sm font-bold text-ink">{legend}</legend>
      <div className="mt-2 flex flex-wrap gap-2">
        {options.map((option) => {
          const checked = chosen.includes(option.code);
          return (
            <label
              key={option.code}
              className={`inline-flex min-h-10 cursor-pointer items-center gap-1.5 rounded-full border px-4 text-sm font-semibold transition-colors focus-within:outline focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-ink ${
                checked
                  ? tone === "brand"
                    ? "border-transparent bg-brand-soft text-brand-text"
                    : "border-transparent bg-info-soft text-info"
                  : full
                    ? "cursor-not-allowed border-line text-ink-subtle"
                    : "border-line-strong bg-surface text-ink hover:bg-muted"
              }`}
            >
              <input
                className="sr-only"
                type="checkbox"
                name={name}
                value={option.code}
                checked={checked}
                disabled={!checked && full}
                onChange={() =>
                  setChosen((current) => (current.includes(option.code) ? current.filter((c) => c !== option.code) : [...current, option.code]))
                }
              />
              {option.name}
              {checked && <span aria-hidden="true">✓</span>}
            </label>
          );
        })}
      </div>
      <p id={hintId} className={`mt-1 text-xs ${full ? "font-medium text-warning" : "text-ink-muted"}`}>
        {full ? t("listing.limitReached", { max }) : t("listing.limitLeft", { count: max - chosen.length })}
      </p>
    </fieldset>
  );
}
