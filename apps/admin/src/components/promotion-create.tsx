"use client";

import { useActionState } from "react";

import { createPromotion } from "@/lib/actions";
import { Card, ErrorPanel } from "./ui";
import type { RestaurantRow } from "@/lib/types";
import { useT } from "@/components/i18n-provider";
import { useKeptForm } from "@/components/action-form";
import { DateTimeField } from "@/components/date-time-fields";

const PLACEMENTS = [
  { value: "explore_featured", label: "src_c_promotion_create.explore_featured_row" },
  { value: "explore_banner", label: "src_c_promotion_create.explore_top_banner" },
  { value: "explore_collection", label: "src_c_promotion_create.explore_collection" },
] as const;

export function PromotionCreate({ restaurants }: { restaurants: RestaurantRow[] }) {
  const t = useT();
  const [state, submit, pending] = useActionState(createPromotion, null);
  const [keptRef, keptSubmit] = useKeptForm(submit, state);

  if (restaurants.length === 0) {
    return (
      <Card title={t("src_c_promotion_create.promote_a_restaurant")}>
        <p className="text-sm text-black/60">
          {t("src_c_promotion_create.the_list_of_restaurants_could_not_be_loa")}
        </p>
      </Card>
    );
  }

  return (
    <Card title={t("src_c_promotion_create.promote_a_restaurant")}>
      <form ref={keptRef} onSubmit={keptSubmit} className="grid gap-3 sm:grid-cols-2">
        <div className="sm:col-span-2">
          <label htmlFor="restaurant_id" className="block text-sm font-medium">
            {t("src_c_promotion_create.restaurant")}
          </label>
          <select
            id="restaurant_id"
            name="restaurant_id"
            required
            className="mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm"
          >
            {restaurants.map((restaurant) => (
              <option key={restaurant.id} value={restaurant.id}>
                {restaurant.name}
              </option>
            ))}
          </select>
        </div>

        <div>
          <label htmlFor="placement" className="block text-sm font-medium">
            {t("src_c_promotion_create.placement")}
          </label>
          <select
            id="placement"
            name="placement"
            className="mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm"
          >
            {PLACEMENTS.map((placement) => (
              <option key={placement.value} value={placement.value}>
                {t(placement.label)}
              </option>
            ))}
          </select>
        </div>

        <div>
          <label htmlFor="priority" className="block text-sm font-medium">
            {t("src_c_promotion_create.priority")}
          </label>
          <input
            id="priority"
            name="priority"
            type="number"
            min={0}
            max={1000}
            defaultValue={50}
            className="mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm"
          />
        </div>

        <div>
          <label htmlFor="starts_at" className="block text-sm font-medium">
            {t("promotions.startsAt")}
          </label>
          <DateTimeField
            id="starts_at"
            name="starts_at"
            required
            className="mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm"
          />
        </div>

        <div>
          <label htmlFor="ends_at" className="block text-sm font-medium">
            {t("promotions.endsAt")}
          </label>
          <DateTimeField
            id="ends_at"
            name="ends_at"
            className="mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm"
          />
        </div>

        {state && !state.ok && (
          <div className="sm:col-span-2">
            <ErrorPanel title={t("src_c_owner_invite.not_created")} detail={state.message} />
          </div>
        )}
        {state?.ok && (
          <p role="status" className="text-sm font-medium text-emerald-800 sm:col-span-2">
            {state.message}
          </p>
        )}

        <div className="sm:col-span-2">
          <button
            type="submit"
            disabled={pending}
            className="rounded-xl bg-primary px-4 py-2 text-sm font-semibold text-on-primary disabled:opacity-60"
          >
            {pending ? t("src_c_owner_invite.creating") : t("src_c_promotion_create.create_promotion")}
          </button>
        </div>
      </form>
    </Card>
  );
}
