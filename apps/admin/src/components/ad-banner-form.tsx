"use client";

import { useActionState, useEffect, useState } from "react";

import { FormIdInput } from "@/components/form-id-input";
import { useT } from "@/components/i18n-provider";
import { createBanner, dishesFor, updateBanner, type AdResult } from "@/lib/ad-actions";
import { toKinshasaInput } from "@/lib/kinshasa-time";
import { SCREEN_NAMES, type AdBanner, type AdMeta, type TargetType } from "@/lib/ad-types";
import { useKeptForm } from "@/components/action-form";
import { DateTimeField } from "@/components/date-time-fields";

export type AdFormChoices = AdMeta & {
  cities: { id: string; name: string; zones: { id: string; name: string }[] }[];
  cuisines: { code: string; name: string }[];
  restaurants: { id: string; name: string }[];
};

const input = "rounded-lg border border-black/20 px-2 py-1 text-sm";

/**
 * Create or change a promoted banner (owner request, like HungerStation).
 *
 * Only the field that goes with the chosen target is shown; "Picked for
 * you" offers restaurants only. Cities and zones: none ticked means
 * everywhere. Times are Kinshasa time.
 */
export function AdBannerForm({ choices, banner }: { choices: AdFormChoices; banner?: AdBanner }) {
  const t = useT();
  const [state, submit, pending] = useActionState<AdResult | null, FormData>(banner ? updateBanner : createBanner, null);
  const [keptRef, keptSubmit] = useKeptForm(submit, state);
  const [placement, setPlacement] = useState<string>(banner?.placement ?? "home_carousel");
  const [targetType, setTargetType] = useState<TargetType>(banner?.target.type ?? "restaurant");
  const [restaurant, setRestaurant] = useState<string>(banner?.target.restaurant_id ?? "");
  const [dishes, setDishes] = useState<{ id: string; name: string }[]>([]);
  const chosenCities = new Set((banner?.cities ?? []).map((c) => c.id));
  const chosenZones = new Set((banner?.zones ?? []).map((z) => z.id));
  const type: TargetType = placement === "picked_for_you" ? "restaurant" : targetType;

  useEffect(() => {
    let cancelled = false;
    if (type === "dish" && restaurant !== "") {
      void dishesFor(restaurant).then((list) => {
        if (!cancelled) setDishes(list);
      });
    }
    return () => {
      cancelled = true;
    };
  }, [type, restaurant]);

  return (
    <form ref={keptRef} onSubmit={keptSubmit} className="grid gap-3 text-sm sm:grid-cols-2">
      <FormIdInput />
      {banner && (
        <>
          <input type="hidden" name="id" value={banner.id} />
          <input type="hidden" name="original_starts_at" value={banner.starts_at} />
          <input type="hidden" name="original_ends_at" value={banner.ends_at ?? ""} />
        </>
      )}

      <label className="flex flex-col text-xs sm:col-span-2">
        <span className="text-black/65">{t("ads.titleField")}</span>
        <input name="title" required minLength={2} maxLength={120} defaultValue={banner?.title} className={input} />
        <span className="mt-1 text-black/55">{t("ads.titleHint")}</span>
      </label>

      <label className="flex flex-col text-xs">
        <span className="text-black/65">{t("ads.placement")}</span>
        <select name="placement" value={placement} onChange={(e) => setPlacement(e.target.value)} className={input}>
          {choices.placements.map((p) => (
            <option key={p.value} value={p.value}>
              {p.label}
            </option>
          ))}
        </select>
      </label>

      <label className="flex flex-col text-xs">
        <span className="text-black/65">{t("ads.target")}</span>
        <select
          name="target_type"
          value={type}
          onChange={(e) => setTargetType(e.target.value as TargetType)}
          disabled={placement === "picked_for_you"}
          className={input}
        >
          {choices.target_types.map((o) => (
            <option key={o.value} value={o.value}>
              {o.label}
            </option>
          ))}
        </select>
        {/* A disabled select is not sent: the value goes in a hidden field. */}
        {placement === "picked_for_you" && <input type="hidden" name="target_type" value="restaurant" />}
      </label>

      {(type === "restaurant" || type === "dish") && (
        <label className="flex flex-col text-xs">
          <span className="text-black/65">{t("ads.restaurant")}</span>
          <select name="target_restaurant_id" value={restaurant} onChange={(e) => setRestaurant(e.target.value)} className={input}>
            <option value="">{t("ads.choose")}</option>
            {choices.restaurants.map((r) => (
              <option key={r.id} value={r.id}>
                {r.name}
              </option>
            ))}
          </select>
        </label>
      )}

      {type === "dish" && (
        <label className="flex flex-col text-xs">
          <span className="text-black/65">{t("ads.dish")}</span>
          <select name="target_item_id" defaultValue={banner?.target.item_id ?? ""} className={input}>
            <option value="">{restaurant === "" ? t("ads.chooseRestaurantFirst") : t("ads.choose")}</option>
            {banner?.target.item_id && !dishes.some((d) => d.id === banner.target.item_id) && (
              <option value={banner.target.item_id}>{banner.target.item_name}</option>
            )}
            {dishes.map((d) => (
              <option key={d.id} value={d.id}>
                {d.name}
              </option>
            ))}
          </select>
        </label>
      )}

      {type === "cuisine" && (
        <label className="flex flex-col text-xs">
          <span className="text-black/65">{t("ads.cuisine")}</span>
          <select name="target_cuisine" defaultValue={banner?.target.cuisine ?? ""} className={input}>
            <option value="">{t("ads.choose")}</option>
            {choices.cuisines.map((c) => (
              <option key={c.code} value={c.code}>
                {c.name}
              </option>
            ))}
          </select>
        </label>
      )}

      {type === "promo_code" && (
        <label className="flex flex-col text-xs">
          <span className="text-black/65">{t("ads.promoCode")}</span>
          <input name="target_promo_code" defaultValue={banner?.target.promo_code ?? ""} pattern="[A-Za-z0-9-]{3,40}" className={`${input} uppercase`} />
          <span className="mt-1 text-black/55">{t("ads.promoCodeHint")}</span>
        </label>
      )}

      {type === "app_link" && (
        <label className="flex flex-col text-xs">
          <span className="text-black/65">{t("ads.screen")}</span>
          <select name="target_app_path" defaultValue={banner?.target.app_path ?? ""} className={input}>
            <option value="">{t("ads.choose")}</option>
            {choices.app_paths.map((path) => (
              <option key={path} value={path}>
                {SCREEN_NAMES[path] ? t(SCREEN_NAMES[path]) : path}
              </option>
            ))}
          </select>
        </label>
      )}

      <label className="flex flex-col text-xs">
        <span className="text-black/65">{t("ads.startsAt")}</span>
        <DateTimeField  name="starts_at" required defaultValue={toKinshasaInput(banner?.starts_at ?? null)} className={input} />
      </label>
      <label className="flex flex-col text-xs">
        <span className="text-black/65">{t("ads.endsAt")}</span>
        <DateTimeField  name="ends_at" defaultValue={toKinshasaInput(banner?.ends_at ?? null)} className={input} />
        <span className="mt-1 text-black/55">{t("ads.timesNote")}</span>
      </label>
      <label className="flex flex-col text-xs">
        <span className="text-black/65">{t("ads.position")}</span>
        <input type="number" name="position" min={0} max={1000} defaultValue={banner?.position ?? 0} className={input} />
        <span className="mt-1 text-black/55">{t("ads.positionHint")}</span>
      </label>

      {!banner && (
        <>
          <label className="flex flex-col text-xs">
            <span className="text-black/65">{t("ads.picture")}</span>
            <input type="file" name="image" accept="image/jpeg,image/png,image/webp" className="text-sm" />
            <span className="mt-1 text-black/55">
              {t("ads.pictureHint", { width: choices.image.min_width, height: choices.image.min_height })}
            </span>
          </label>
          <label className="flex items-center gap-2 text-xs">
            <input type="checkbox" name="active" defaultChecked /> {t("ads.activeNow")}
          </label>
        </>
      )}

      <fieldset className="sm:col-span-2">
        <legend className="text-xs text-black/65">{t("ads.where")}</legend>
        <div className="mt-1 space-y-2">
          {choices.cities.map((city) => (
            <div key={city.id}>
              <label className="flex items-center gap-2 font-medium">
                <input type="checkbox" name="city_ids" value={city.id} defaultChecked={chosenCities.has(city.id)} /> {city.name}
              </label>
              {city.zones.length > 0 && (
                <div className="ml-6 flex flex-wrap gap-3 text-xs">
                  {city.zones.map((zone) => (
                    <label key={zone.id} className="flex items-center gap-1">
                      <input type="checkbox" name="zone_ids" value={zone.id} defaultChecked={chosenZones.has(zone.id)} /> {zone.name}
                    </label>
                  ))}
                </div>
              )}
            </div>
          ))}
        </div>
        <p className="mt-1 text-xs text-black/55">{t("ads.whereHint")}</p>
      </fieldset>

      <div className="sm:col-span-2">
        <button type="submit" disabled={pending} className="rounded-lg bg-primary px-3 py-1.5 text-xs font-semibold text-on-primary disabled:opacity-60">
          {pending ? t("common.saving") : banner ? t("common.save") : t("ads.create")}
        </button>
        {state && (
          <p role="status" className={state.ok ? "mt-1 text-xs text-emerald-800" : "mt-1 text-xs text-red-800"}>
            {state.message}
          </p>
        )}
      </div>
    </form>
  );
}
