"use client";

import { useState, useTransition } from "react";

import { saveAutoAccept } from "@/lib/ops-actions";
import type { AutoAccept } from "@/lib/ops-types";
import { ErrorPanel, FieldError, Pill } from "@/components/ui";
import { prepProblem } from "@/lib/price-input";
import { useT } from "@/components/i18n-provider";

/**
 * Accept new orders without pressing Accept (restaurant ops, item 3), only
 * inside opening hours and for the channels chosen. The kitchen screen
 * still rings once for each and prints its ticket when automatic printing
 * is on. When TastyLife has decided it for this branch, that is said and
 * the switch shows the decision.
 */
export function AutoAcceptSettings({ branchId, settings }: { branchId: string; settings: AutoAccept }) {
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);
  const [enabled, setEnabled] = useState(settings.owner_choice);
  const [channels, setChannels] = useState<string[]>(settings.channels);
  const [prep, setPrep] = useState<string>(settings.preparation_minutes === null ? "" : String(settings.preparation_minutes));

  const prepValue = prep.trim() === "" ? null : Number(prep);
  const prepIssue = prepProblem(prep);
  const valid = channels.length > 0 && prepIssue === null;

  function toggle(channel: string) {
    setSaved(false);
    setChannels((current) => (current.includes(channel) ? current.filter((c) => c !== channel) : [...current, channel]));
  }

  function save() {
    setError(null);
    setSaved(false);
    startTransition(async () => {
      const result = await saveAutoAccept(branchId, { enabled, channels, preparation_minutes: prepValue });
      if (result.ok) setSaved(true);
      else setError(result.message);
    });
  }

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-center gap-2 text-sm">
        <Pill tone={settings.enabled ? "good" : "neutral"}>{settings.enabled ? t("autoAccept.on") : t("autoAccept.off")}</Pill>
        {settings.set_by_tastylife && (
          <span role="note" className="text-black/70">
            {settings.set_by_tastylife === "on" ? t("autoAccept.forcedOn") : t("autoAccept.forcedOff")}
            {settings.note ? ` — ${settings.note}` : ""}
          </span>
        )}
      </div>

      <label className="flex min-h-11 items-center gap-2 text-sm">
        <input
          type="checkbox"
          checked={enabled}
          onChange={(e) => {
            setEnabled(e.target.checked);
            setSaved(false);
          }}
          className="h-5 w-5"
        />
        <span>
          {t("autoAccept.switch")}
          <span className="block text-xs text-black/65">{t("autoAccept.hint")}</span>
        </span>
      </label>

      <fieldset className="flex flex-wrap gap-4 text-sm">
        <legend className="mb-1 font-medium">{t("autoAccept.channels")}</legend>
        {["delivery", "pickup"].map((c) => (
          <label key={c} className="flex min-h-11 items-center gap-2">
            <input type="checkbox" checked={channels.includes(c)} onChange={() => toggle(c)} className="h-5 w-5" />
            {t(`channelHours.${c as "delivery" | "pickup"}`)}
          </label>
        ))}
      </fieldset>

      <label className="block text-sm">
        <span className="block font-medium">{t("autoAccept.prep")}</span>
        <input
          type="number"
          inputMode="numeric"
          min={5}
          max={180}
          placeholder={String(settings.default_preparation_minutes)}
          value={prep}
          aria-invalid={prepIssue ? true : undefined}
          aria-describedby={prepIssue ? `auto-accept-prep-${branchId}-error` : undefined}
          onChange={(e) => {
            setPrep(e.target.value);
            setSaved(false);
          }}
          className="mt-1 min-h-11 w-32 rounded-xl border border-black/15 bg-white px-3"
        />
        <FieldError id={`auto-accept-prep-${branchId}-error`} message={prepIssue ? t("field.prepRange") : null} />
        <span className="mt-1 block text-xs text-black/65">
          {t("autoAccept.prepHint", { minutes: settings.default_preparation_minutes })}
        </span>
      </label>

      <div className="flex items-center gap-3">
        <button
          type="button"
          disabled={!valid || pending}
          onClick={save}
          className="min-h-11 rounded-xl bg-ink px-4 text-sm font-semibold text-white disabled:opacity-40"
        >
          {pending ? t("common.saving") : t("autoAccept.save")}
        </button>
        {saved && (
          <span role="status" className="text-sm text-emerald-800">
            {t("autoAccept.saved")}
          </span>
        )}
      </div>

      {error && <ErrorPanel title={t("autoAccept.failed")} detail={error} />}
    </div>
  );
}
