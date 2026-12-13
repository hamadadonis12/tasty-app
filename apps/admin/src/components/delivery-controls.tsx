"use client";

import { useActionState } from "react";

import { cancelDelivery, markDelivered, reassignDelivery, unlockHandover, type ActionResult } from "@/lib/actions";
import { Card, ErrorPanel } from "./ui";
import { ConfirmSubmit } from "@/components/confirm-submit";
import { useT } from "@/components/i18n-provider";
import { useKeptForm } from "@/components/action-form";

/**
 * What an administrator can do to a delivery in flight: reassign, cancel,
 * and - once the driver has the food - mark it delivered (report R5).
 *
 * Each takes a mandatory reason, both are recorded against the administrator's
 * name, and neither is a one-tap button: a delivery already on a bike affects
 * a rider's evening and a customer waiting for dinner, so the form asks for
 * the reason before it will submit at all.
 */
export function DeliveryControls({
  deliveryId,
  handoverLocked = false,
  canMarkDelivered = false,
}: {
  deliveryId: string;
  handoverLocked?: boolean;
  canMarkDelivered?: boolean;
}) {
  const t = useT();
  return (
    <div className="grid gap-4 md:grid-cols-2">
      {handoverLocked && (
        <Intervention
          title={t("delivery.unlockTitle")}
          explanation={t("delivery.unlockExplain")}
          verb={t("delivery.unlockVerb")}
          action={unlockHandover}
          deliveryId={deliveryId}
          destructive={false}
        />
      )}
      {canMarkDelivered && (
        <Intervention
          title={t("delivery.markDeliveredTitle")}
          explanation={t("delivery.markDeliveredExplain")}
          verb={t("delivery.markDeliveredVerb")}
          action={markDelivered}
          deliveryId={deliveryId}
          destructive={false}
        />
      )}
      <Intervention
        title={t("src_c_delivery_controls.reassign")}
        explanation={t("src_c_delivery_controls.takes_the_delivery_off_this_driver_and_o")}
        verb={t("src_c_delivery_controls.reassign_to_dispatch")}
        action={reassignDelivery}
        deliveryId={deliveryId}
        destructive={false}
      />
      <Intervention
        title={t("src_c_delivery_controls.cancel")}
        explanation={t("src_c_delivery_controls.ends_the_delivery_the_customer_s_order_i")}
        verb={t("src_c_delivery_controls.cancel_this_delivery")}
        action={cancelDelivery}
        deliveryId={deliveryId}
        destructive
      />
    </div>
  );
}

function Intervention({
  title,
  explanation,
  verb,
  action,
  deliveryId,
  destructive,
}: {
  title: string;
  explanation: string;
  verb: string;
  action: (state: ActionResult | null, formData: FormData) => Promise<ActionResult>;
  deliveryId: string;
  destructive: boolean;
}) {
  const t = useT();
  const [state, submit, pending] = useActionState(action, null);
  const [keptRef, keptSubmit] = useKeptForm(submit, state);

  return (
    <Card title={title}>
      <p className="text-sm text-black/60">{explanation}</p>

      <form ref={keptRef} onSubmit={keptSubmit} className="mt-3 space-y-3">
        <input type="hidden" name="delivery" value={deliveryId} />

        <div>
          <label htmlFor={`${title}-reason`} className="block text-sm font-medium">
            {t("src_c_delivery_controls.reason")}
          </label>
          <input
            id={`${title}-reason`}
            name="reason"
            required
            minLength={3}
            placeholder={t("src_c_delivery_controls.recorded_in_the_audit_trail")}
            className="mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm"
          />
        </div>

        {state && !state.ok && <ErrorPanel title={t("src_c_delivery_controls.not_done")} detail={state.message} />}
        {state?.ok && (
          <p role="status" className="text-sm font-medium text-emerald-800">
            {state.message}
          </p>
        )}

        <ConfirmSubmit
          label={verb}
          pendingLabel={t("src_c_delivery_controls.working")}
          pending={pending}
          className={`w-full rounded-xl px-4 py-2 text-sm font-semibold disabled:opacity-60 ${
            destructive ? "bg-red-700 text-white" : "border border-black/20"
          }`}
        />
      </form>
    </Card>
  );
}
