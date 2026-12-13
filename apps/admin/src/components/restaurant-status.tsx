"use client";

import { useActionState, useState } from "react";

import { changeRestaurantStatus } from "@/lib/actions";
import { statusNeedsReason } from "@/lib/rules";
import { Card, ErrorPanel } from "./ui";
import { ConfirmSubmit } from "@/components/confirm-submit";
import { useT } from "@/components/i18n-provider";
import { useKeptForm } from "@/components/action-form";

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
  allowed,
}: {
  restaurantId: string;
  current: string;
  /** Where the API lets this status go (audit G-176); every option when absent. */
  allowed?: string[];
}) {
  const t = useT();
  const [state, submit, pending] = useActionState(changeRestaurantStatus, null);
  const [keptRef, keptSubmit] = useKeptForm(submit, state);
  const [status, setStatus] = useState(current);
  // The current status and the moves the API allows, nothing else.
  const offered = (value: string) => allowed === undefined || value === current || allowed.includes(value);

  return (
    <Card title={t("src_c_restaurant_status.status")}>
      <form ref={keptRef} onSubmit={keptSubmit} className="space-y-3">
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
            className="mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm"
          >
            {offered("active") && <option value="active">{t("src_c_restaurant_status.active_takes_orders")}</option>}
            {offered("pending") && <option value="pending">{t("src_c_restaurant_status.pending_not_yet_live")}</option>}
            {offered("suspended") && (
              <option value="suspended">{t("src_c_restaurant_status.suspended_stops_orders_now")}</option>
            )}
            {/* The API's "closed" status had no option here (audit NF-145). */}
            {offered("closed") && <option value="closed">{t("restaurantStatus.closed")}</option>}
          </select>
        </div>

        <div>
          <label htmlFor="status-reason" className="block text-sm font-medium">
            Reason {statusNeedsReason(status) ? null : <span className="text-black/65">{t("src_c_restaurant_status.optional")}</span>}
          </label>
          <input
            id="status-reason"
            name="reason"
            required={statusNeedsReason(status)}
            placeholder={t("src_c_restaurant_status.shown_to_the_owner")}
            className="mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm"
          />
        </div>

        {state && !state.ok && <ErrorPanel title={t("src_c_restaurant_status.not_changed")} detail={state.message} />}
        {state?.ok && (
          <p role="status" className="text-sm font-medium text-emerald-800">
            {state.message}
          </p>
        )}

        {status === current ? (
          <button type="button" disabled className="rounded-xl bg-primary px-4 py-2 text-sm font-semibold text-on-primary opacity-60">
            {t("src_c_restaurant_status.no_change")}
          </button>
        ) : (
          <ConfirmSubmit
            label={t("restaurantStatus.set", { status })}
            pendingLabel={t("src_c_restaurant_status.saving")}
            pending={pending}
            className={`rounded-xl px-4 py-2 text-sm font-semibold disabled:opacity-60 ${
              status === "suspended" ? "bg-red-700 text-white" : "bg-primary text-on-primary"
            }`}
          />
        )}
      </form>
    </Card>
  );
}
