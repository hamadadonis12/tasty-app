"use client";

import { useActionState } from "react";

import { createOwner } from "@/lib/actions";
import { Card, ErrorPanel } from "./ui";
import { useT } from "@/components/i18n-provider";
import { useKeptForm } from "@/components/action-form";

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
  const t = useT();
  const [state, submit, pending] = useActionState(createOwner, null);
  const [keptRef, keptSubmit] = useKeptForm(submit, state);

  return (
    <Card title={t("src_c_owner_invite.add_an_owner")}>
      <p className="text-sm text-black/60">
        {t("manual.ownerInviteIntro", { restaurant: restaurantName })}
      </p>

      <form ref={keptRef} onSubmit={keptSubmit} className="mt-3 space-y-3">
        <input type="hidden" name="restaurant_id" value={restaurantId} />

        <div>
          <label htmlFor="owner-name" className="block text-sm font-medium">
            {t("src_c_owner_invite.name")}
          </label>
          <input
            id="owner-name"
            name="name"
            required
            className="mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm"
          />
        </div>

        <div>
          <label htmlFor="owner-email" className="block text-sm font-medium">
            {t("src_c_owner_invite.email")}
          </label>
          <input
            id="owner-email"
            name="email"
            type="email"
            required
            className="mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm"
          />
        </div>

        {state && !state.ok && <ErrorPanel title={t("src_c_owner_invite.not_created")} detail={state.message} />}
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
          {pending ? t("src_c_owner_invite.creating") : t("src_c_owner_invite.create_owner")}
        </button>
      </form>
    </Card>
  );
}
