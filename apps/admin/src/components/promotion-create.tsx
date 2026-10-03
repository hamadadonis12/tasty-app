"use client";

import { useActionState } from "react";

import { createPromotion } from "@/lib/actions";
import { Card, ErrorPanel } from "./ui";
import type { RestaurantRow } from "@/lib/types";

const PLACEMENTS = [
  { value: "explore_featured", label: "Explore — featured row" },
  { value: "explore_banner", label: "Explore — top banner" },
  { value: "explore_collection", label: "Explore — collection" },
];

export function PromotionCreate({ restaurants }: { restaurants: RestaurantRow[] }) {
  const [state, submit, pending] = useActionState(createPromotion, null);

  if (restaurants.length === 0) {
    return (
      <Card title="Promote a restaurant">
        <p className="text-sm text-black/60">
          The list of restaurants could not be loaded, so there is nothing to choose from.
        </p>
      </Card>
    );
  }

  return (
    <Card title="Promote a restaurant">
      <form action={submit} className="grid gap-3 sm:grid-cols-2">
        <div className="sm:col-span-2">
          <label htmlFor="restaurant_id" className="block text-sm font-medium">
            Restaurant
          </label>
          <select
            id="restaurant_id"
            name="restaurant_id"
            required
            className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-2 text-sm"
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
            Placement
          </label>
          <select
            id="placement"
            name="placement"
            className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-2 text-sm"
          >
            {PLACEMENTS.map((placement) => (
              <option key={placement.value} value={placement.value}>
                {placement.label}
              </option>
            ))}
          </select>
        </div>

        <div>
          <label htmlFor="priority" className="block text-sm font-medium">
            Priority
          </label>
          <input
            id="priority"
            name="priority"
            type="number"
            min={0}
            max={1000}
            defaultValue={50}
            className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-2 text-sm"
          />
        </div>

        <div>
          <label htmlFor="starts_at" className="block text-sm font-medium">
            Starts
          </label>
          <input
            id="starts_at"
            name="starts_at"
            type="datetime-local"
            required
            className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-2 text-sm"
          />
        </div>

        <div>
          <label htmlFor="ends_at" className="block text-sm font-medium">
            Ends <span className="text-black/50">(optional)</span>
          </label>
          <input
            id="ends_at"
            name="ends_at"
            type="datetime-local"
            className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-2 text-sm"
          />
        </div>

        {state && !state.ok && (
          <div className="sm:col-span-2">
            <ErrorPanel title="Not created" detail={state.message} />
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
            className="rounded-xl bg-ink px-4 py-2 text-sm font-semibold text-white disabled:opacity-60"
          >
            {pending ? "Creating…" : "Create promotion"}
          </button>
        </div>
      </form>
    </Card>
  );
}
