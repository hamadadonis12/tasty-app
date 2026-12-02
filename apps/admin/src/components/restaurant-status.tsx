"use client";

import { useActionState, useState } from "react";

import { changeRestaurantStatus } from "@/lib/actions";
import { statusNeedsReason } from "@/lib/rules";
import { Card, ErrorPanel } from "./ui";
import { ConfirmSubmit } from "@/components/confirm-submit";
import { useT } from "@/components/i18n-provider";

/**
 * Turning a restaurant on or off.
 *
 * Suspending one stops its orders immediately, which is why anything other
 * than activating demands a reason: the owner sees it, and so does the audit
 * trail.
 */
export function RestaurantStatusForm({
  restaurantId,
  current,
}: {
  restaurantId: string;
  current: string;
}) {
  const t = useT();
  const [state, submit, pending] = useActionState(changeRestaurantStatus, null);
  const [status, setStatus] = useState(current);

  return (
    <Card title={t("src_c_restaurant_status.status")}>
      <form action={submit} className="space-y-3">
        <input type="hidden" name="restaurant" value={restaurantId} />

        <div>
          <label htmlFor="status" className="block text-sm font-medium">
            {t("src_c_restaurant_status.set_status")}
          </label>
          <select
            id="status"
            name="status"
            value={status}
            onChange={(event) => setStatus(event.target.value)}
            className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-2 text-sm"
          >
            <option value="active">{t("src_c_restaurant_status.active_takes_orders")}</option>
            <option value="pending">{t("src_c_restaurant_status.pending_not_yet_live")}</option>
            <option value="suspended">{t("src_c_restaurant_status.suspended_stops_orders_now")}</option>
            {/* The API's "closed" status had no option here (audit NF-145). */}
            <option value="closed">{t("restaurantStatus.closed")}</option>
          </select>
        </div>

        <div>
          <label htmlFor="status-reason" className="block text-sm font-medium">
            Reason {statusNeedsReason(status) ? null : <span className="text-black/50">{t("src_c_restaurant_status.optional")}</span>}
          </label>
          <input
            id="status-reason"
            name="reason"
            required={statusNeedsReason(status)}
            placeholder={t("src_c_restaurant_status.shown_to_the_owner")}
            className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-2 text-sm"
          />
        </div>

        {state && !state.ok && <ErrorPanel title={t("src_c_restaurant_status.not_changed")} detail={state.message} />}
        {state?.ok && (
          <p role="status" className="text-sm font-medium text-emerald-800">
            {state.message}
          </p>
        )}

        {status === current ? (
          <button type="button" disabled className="rounded-xl bg-ink px-4 py-2 text-sm font-semibold text-white opacity-60">
            {t("src_c_restaurant_status.no_change")}
          </button>
        ) : (
          <ConfirmSubmit
            label={t("restaurantStatus.set", { status })}
            pendingLabel={t("src_c_restaurant_status.saving")}
            pending={pending}
            className={`rounded-xl px-4 py-2 text-sm font-semibold disabled:opacity-60 ${
              status === "suspended" ? "bg-red-700 text-white" : "bg-ink text-white"
            }`}
          />
        )}
      </form>
    </Card>
  );
}
