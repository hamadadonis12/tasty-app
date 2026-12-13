"use client";

import { useActionState } from "react";

import { setFeatureOverride } from "@/lib/actions";
import { useT } from "@/components/i18n-provider";
import { useKeptForm } from "@/components/action-form";

/**
 * On for everyone, off for everyone, or back to the gradual rollout. With a
 * city (tracker G-124): on or off in that city, or back to the setting for
 * everyone.
 */
export function FeatureOverride({ feature, current, city }: { feature: string; current: "on" | "off" | null; city?: string }) {
  const t = useT();
  const [state, submit, pending] = useActionState(setFeatureOverride, null);
  const [keptRef, keptSubmit] = useKeptForm(submit, state);

  return (
    <form ref={keptRef} onSubmit={keptSubmit} className="space-y-2 text-sm">
      <input type="hidden" name="feature" value={feature} />
      {city !== undefined && <input type="hidden" name="city" value={city} />}
      <label className="block">
        <span className="sr-only">{t("features.setting")}</span>
        <select name="override" defaultValue={current ?? ""} className="rounded-lg border border-black/20 px-2 py-1">
          <option value="">{city === undefined ? t("features.followRollout") : t("features.followEveryone")}</option>
          <option value="on">{city === undefined ? t("features.onForAll") : t("features.onInCity")}</option>
          <option value="off">{city === undefined ? t("features.offForAll") : t("features.offInCity")}</option>
        </select>
      </label>
      <label className="block">
        <span className="sr-only">{t("features.reason")}</span>
        <input
          name="reason"
          required
          minLength={3}
          maxLength={500}
          placeholder={t("features.reason")}
          className="w-full rounded-lg border border-black/20 px-2 py-1"
        />
      </label>
      <button
        type="submit"
        disabled={pending}
        className="rounded-lg bg-primary px-3 py-1.5 text-xs font-semibold text-on-primary disabled:opacity-60"
      >
        {pending ? t("common.saving") : t("common.save")}
      </button>
      {state && (
        <p role="status" className={state.ok ? "text-xs text-emerald-800" : "text-xs text-red-800"}>
          {state.message}
        </p>
      )}
    </form>
  );
}
