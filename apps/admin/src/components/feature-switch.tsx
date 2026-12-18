"use client";

import { useActionState, useState } from "react";

import { setFeatureOverride } from "@/lib/actions";
import { useT } from "@/components/i18n-provider";

/**
 * One feature switch as a toggle (design 2027, board "Switches"). The toggle
 * shows whether the feature is on for everyone now; flipping it asks for a
 * reason (kept in the audit log) before anything changes. "Back to the
 * rollout" removes the override.
 */
export function FeatureSwitch({
  feature,
  title,
  description,
  override,
  rollout,
}: {
  feature: string;
  title: string;
  description: string;
  override: "on" | "off" | null;
  rollout: number;
}) {
  const t = useT();
  const [state, submit, pending] = useActionState(setFeatureOverride, null);
  const on = override === "on" || (override === null && rollout >= 100);
  const partial = override === null && rollout > 0 && rollout < 100;
  const [wanted, setWanted] = useState<"on" | "off" | "" | null>(null);
  // The answer the form was opened with: a newer successful answer closes it.
  const [openedWith, setOpenedWith] = useState<typeof state>(null);
  const ask = (next: "on" | "off" | "" | null) => {
    setOpenedWith(state);
    setWanted(next);
  };
  const open = wanted !== null && !(state !== openedWith && state?.ok);

  const id = `switch-${feature}`;

  return (
    <div className="py-3.5">
      <div className="flex items-start gap-4">
        <div className="min-w-0 flex-1">
          <p id={`${id}-label`} className="text-sm font-semibold text-ink">
            {title}
          </p>
          <p className="mt-0.5 text-[0.8125rem] text-ink-muted">{description}</p>
          <p className="mt-1 text-xs text-ink-subtle">
            {override === null
              ? partial
                ? t("features.rolloutShare", { percent: rollout })
                : t("features.followRollout")
              : override === "on"
                ? t("features.onForAll")
                : t("features.offForAll")}
          </p>
        </div>
        <button
          type="button"
          role="switch"
          aria-checked={on}
          aria-labelledby={`${id}-label`}
          onClick={() => ask(on ? "off" : "on")}
          className={`relative mt-0.5 inline-flex h-7 w-12 shrink-0 items-center rounded-full transition-colors ${
            on ? "bg-success" : partial ? "bg-warning" : "bg-line-strong"
          }`}
        >
          <span className={`inline-block h-5.5 w-5.5 rounded-full bg-surface shadow transition-transform ${on ? "translate-x-[1.375rem]" : "translate-x-[0.25rem]"}`} />
        </button>
      </div>

      {open && (
        <form action={submit} className="mt-3 space-y-2 rounded-xl border border-line bg-muted p-3 text-sm">
          <input type="hidden" name="feature" value={feature} />
          <input type="hidden" name="override" value={wanted} />
          <p className="font-medium text-ink">
            {wanted === "on" ? t("features.confirmOn", { name: title }) : wanted === "off" ? t("features.confirmOff", { name: title }) : t("features.confirmRollout", { name: title })}
          </p>
          <label className="block">
            <span className="sr-only">{t("features.reason")}</span>
            <input
              name="reason"
              required
              minLength={3}
              maxLength={500}
              autoFocus
              placeholder={t("features.reason")}
              className="min-h-10 w-full rounded-lg border border-line-strong bg-surface px-3"
            />
          </label>
          <div className="flex flex-wrap items-center gap-2">
            <button type="submit" disabled={pending} className="min-h-9 rounded-lg bg-ink px-3.5 font-semibold text-surface disabled:opacity-60">
              {pending ? t("common.saving") : t("common.save")}
            </button>
            <button type="button" onClick={() => ask(null)} className="min-h-9 rounded-lg px-3 text-ink-muted hover:bg-surface">
              {t("common.cancel")}
            </button>
            {override !== null && wanted !== "" && (
              <button type="button" onClick={() => setWanted("")} className="ml-auto min-h-9 rounded-lg px-3 text-ink-muted underline-offset-2 hover:underline">
                {t("features.backToRollout")}
              </button>
            )}
          </div>
        </form>
      )}

      {state && (
        <p role="status" className={`mt-2 text-xs ${state.ok ? "text-success" : "text-danger"}`}>
          {state.message}
        </p>
      )}
    </div>
  );
}
