"use client";

import { useActionState, useEffect, useRef, useState, useTransition } from "react";

import { useT } from "@/components/i18n-provider";
import { previewAudience, rulesFromForm, saveSegment } from "@/lib/advanced-actions";
import type { AudienceCount, Option, Segment } from "@/lib/advanced-types";
import { DateField as DayBox } from "@/components/date-time-fields";

const LANGUAGES = ["en", "fr", "ln", "sw"];
const PLATFORMS = ["android", "ios", "huawei"];

/**
 * Building a customer segment from rules, with the live count (close-out:
 * marketing). Every change is counted again after a short pause; only
 * customers who agreed to offers are counted, as only they would be sent
 * anything.
 */
export function SegmentBuilder({
  segment,
  cities,
  cuisines,
  tiers,
  zones = [],
}: {
  segment?: Segment;
  cities: Option[];
  cuisines: Option[];
  tiers: { code: string; name: string }[];
  /** Delivery zones by city: customers with a saved address inside one of the ticked zones. */
  zones?: { city: string; zones: Option[] }[];
}) {
  const t = useT();
  const form = useRef<HTMLFormElement>(null);
  const [count, setCount] = useState<AudienceCount | null | undefined>(undefined);
  const [counting, startCounting] = useTransition();
  const [state, submit, pending] = useActionState(saveSegment, null);
  const timer = useRef<number | undefined>(undefined);
  const r = segment?.rules ?? {};

  const recount = () => {
    window.clearTimeout(timer.current);
    timer.current = window.setTimeout(() => {
      if (!form.current) return;
      const data = new FormData(form.current);
      startCounting(async () => setCount(await previewAudience(await rulesFromForm(data))));
    }, 400);
  };

  useEffect(() => {
    recount();
    return () => window.clearTimeout(timer.current);
    // Counted once on opening; afterwards on each change.
  }, []);

  const multi = (name: string, options: { value: string; label: string }[], chosen: string[] = []) => (
    <fieldset className="text-xs">
      <legend className="text-black/65">{t(`mkt.rule_${name}` as "mkt.rule_city_ids")}</legend>
      <div className="mt-1 flex flex-wrap gap-2">
        {options.map((o) => (
          <label key={o.value} className="flex items-center gap-1">
            <input type="checkbox" name={name} value={o.value} defaultChecked={chosen.includes(o.value)} /> {o.label}
          </label>
        ))}
      </div>
    </fieldset>
  );

  return (
    <form ref={form} action={submit} onChange={recount} className="space-y-3 text-sm">
      {segment && <input type="hidden" name="segment" value={segment.id} />}
      <label className="flex flex-col text-xs">
        <span className="text-black/65">{t("mkt.segmentName")}</span>
        <input name="name" required defaultValue={segment?.name} className="rounded-lg border border-black/20 px-2 py-1 text-sm" />
      </label>
      {cities.length > 0 && multi("city_ids", cities.map((c) => ({ value: c.id, label: c.name })), r.city_ids)}
      {zones.some((c) => c.zones.length > 0) && (
        <fieldset className="text-xs" data-testid="zone-picker">
          <legend className="text-black/65">{t("mkt.rule_zone_ids")}</legend>
          <p className="mt-0.5 text-black/60">{t("mkt.zoneHint")}</p>
          <div className="mt-2 grid gap-3 sm:grid-cols-2">
            {zones
              .filter((c) => c.zones.length > 0)
              .map((c) => (
                <div key={c.city} className="rounded-lg border border-line p-2">
                  <p className="mb-1 font-medium text-black/70">{c.city}</p>
                  <div className="flex flex-wrap gap-x-3 gap-y-1">
                    {c.zones.map((z) => (
                      <label key={z.id} className="flex items-center gap-1">
                        <input type="checkbox" name="zone_ids" value={z.id} defaultChecked={(r.zone_ids ?? []).includes(z.id)} /> {z.name}
                      </label>
                    ))}
                  </div>
                </div>
              ))}
          </div>
        </fieldset>
      )}
      {cuisines.length > 0 && multi("cuisine_ids", cuisines.map((c) => ({ value: c.id, label: c.name })), r.cuisine_ids)}
      {multi("languages", LANGUAGES.map((l) => ({ value: l, label: l.toUpperCase() })), r.languages)}
      {multi("platforms", PLATFORMS.map((p) => ({ value: p, label: p })), r.platforms)}
      {tiers.length > 0 && multi("tiers", tiers.map((x) => ({ value: x.code, label: x.name })), r.tiers)}
      <div className="grid gap-2 md:grid-cols-4">
        <Num name="min_orders" label={t("mkt.rule_min_orders")} value={r.min_orders} />
        <Num name="max_orders" label={t("mkt.rule_max_orders")} value={r.max_orders} />
        <Num name="lapsed_days" label={t("mkt.rule_lapsed_days")} value={r.lapsed_days} />
        <label className="flex items-center gap-1 text-xs">
          <input type="checkbox" name="never_ordered" defaultChecked={r.never_ordered === true} /> {t("mkt.rule_never_ordered")}
        </label>
        <DateField name="last_order_after" label={t("mkt.rule_last_order_after")} value={r.last_order_after} />
        <DateField name="last_order_before" label={t("mkt.rule_last_order_before")} value={r.last_order_before} />
        <Num name="spend_min" label={t("mkt.rule_spend_min")} value={r.spend_min === undefined ? undefined : r.spend_min / 100} />
        <Num name="spend_max" label={t("mkt.rule_spend_max")} value={r.spend_max === undefined ? undefined : r.spend_max / 100} />
        <label className="flex flex-col text-xs">
          <span className="text-black/65">{t("mkt.rule_spend_currency")}</span>
          <select name="spend_currency" defaultValue={r.spend_currency ?? "CDF"} className="rounded-lg border border-black/20 px-2 py-1 text-sm">
            <option value="CDF">CDF</option>
            <option value="USD">USD</option>
          </select>
        </label>
      </div>

      <p role="status" aria-live="polite" className="rounded-lg bg-sky-50 px-3 py-2 text-sm text-sky-900">
        {count === undefined || counting
          ? t("mkt.counting")
          : count === null
            ? t("mkt.countFailed")
            : `${t("mkt.liveCount", { people: count.people, withApp: count.with_app })}${
                // "0 phones" explained (staging report, S8).
                count.push_configured === false ? ` ${t("messages.pushNotSetUp")}` : count.with_app === 0 && count.people > 0 ? ` ${t("messages.noPhones")}` : ""
              }`}
      </p>

      <button type="submit" disabled={pending} className="rounded-lg bg-primary px-3 py-1.5 text-xs font-semibold text-on-primary disabled:opacity-60">
        {pending ? t("common.saving") : t("mkt.saveSegment")}
      </button>
      {state && <p className={state.ok ? "text-xs text-emerald-800" : "text-xs text-red-800"}>{state.message}</p>}
    </form>
  );
}

function Num({ name, label, value }: { name: string; label: string; value?: number }) {
  return (
    <label className="flex flex-col text-xs">
      <span className="text-black/65">{label}</span>
      <input name={name} type="number" min={0} defaultValue={value} className="rounded-lg border border-black/20 px-2 py-1 text-sm" />
    </label>
  );
}

function DateField({ name, label, value }: { name: string; label: string; value?: string }) {
  return (
    <label className="flex flex-col text-xs">
      <span className="text-black/65">{label}</span>
      <DayBox name={name} defaultValue={value} aria-label={label} />
    </label>
  );
}
