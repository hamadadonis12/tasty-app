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
}: {
  name: string;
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
      <legend className="font-semibold">{legend}</legend>
      <div className="mt-2 flex flex-wrap gap-3">
        {options.map((option) => {
          const checked = chosen.includes(option.code);
          return (
            <label
              key={option.code}
              className={`flex min-h-11 items-center gap-2 rounded-xl border border-black/10 px-3 ${!checked && full ? "opacity-50" : ""}`}
            >
              <input
                type="checkbox"
                name={name}
                value={option.code}
                checked={checked}
                disabled={!checked && full}
                onChange={() =>
                  setChosen((current) => (current.includes(option.code) ? current.filter((c) => c !== option.code) : [...current, option.code]))
                }
              />{" "}
              {option.name}
            </label>
          );
        })}
      </div>
      <p id={hintId} className={`mt-1 text-xs ${full ? "font-medium text-amber-900" : "text-black/60"}`}>
        {full ? t("listing.limitReached", { max }) : t("listing.limitLeft", { count: max - chosen.length })}
      </p>
    </fieldset>
  );
}
