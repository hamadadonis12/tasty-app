"use client";

import { useActionState } from "react";

import { createOwner } from "@/lib/actions";
import { Card, ErrorPanel } from "./ui";

/**
 * Giving somebody the keys to a restaurant.
 *
 * The account is created by the backend, with the owner role and the
 * restaurant already attached, so there is no window in which an account
 * exists without the permissions that make it useful or with more than it
 * should have.
 */
export function OwnerInvite({
  restaurantId,
  restaurantName,
}: {
  restaurantId: string;
  restaurantName: string;
}) {
  const [state, submit, pending] = useActionState(createOwner, null);

  return (
    <Card title="Add an owner">
      <p className="text-sm text-black/60">
        Creates an owner account for {restaurantName} and emails them a link to choose their
        password. The link lasts three days; after that they can use &ldquo;Forgot your
        password?&rdquo;.
      </p>

      <form action={submit} className="mt-3 space-y-3">
        <input type="hidden" name="restaurant_id" value={restaurantId} />

        <div>
          <label htmlFor="owner-name" className="block text-sm font-medium">
            Name
          </label>
          <input
            id="owner-name"
            name="name"
            required
            className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-2 text-sm"
          />
        </div>

        <div>
          <label htmlFor="owner-email" className="block text-sm font-medium">
            Email
          </label>
          <input
            id="owner-email"
            name="email"
            type="email"
            required
            className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-2 text-sm"
          />
        </div>

        {state && !state.ok && <ErrorPanel title="Not created" detail={state.message} />}
        {state?.ok && (
          <p role="status" className="text-sm font-medium text-emerald-800">
            {state.message}
          </p>
        )}

        <button
          type="submit"
          disabled={pending}
          className="rounded-xl border border-black/20 px-4 py-2 text-sm font-semibold disabled:opacity-60"
        >
          {pending ? "Creating…" : "Create owner"}
        </button>
      </form>
    </Card>
  );
}
