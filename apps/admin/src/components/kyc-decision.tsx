"use client";

import { useActionState, useState } from "react";

import { decideKyc } from "@/lib/actions";
import { kycAllowedNext, kycNeedsReason } from "@/lib/rules";
import { Card, ErrorPanel } from "./ui";
import { ConfirmSubmit } from "@/components/confirm-submit";
import { useT } from "@/components/i18n-provider";
import { useKeptForm } from "@/components/action-form";

const DECISIONS = [
  { value: "approved", label: "src_c_kyc_decision.approve", hint: "src_c_kyc_decision.they_can_start_accepting_offers" },
  { value: "rejected", label: "src_c_kyc_decision.reject", hint: "src_c_kyc_decision.they_cannot_work_the_reason_is_shown_to_" },
  { value: "suspended", label: "src_c_kyc_decision.suspend", hint: "src_c_kyc_decision.stops_work_now_reversible" },
  { value: "pending", label: "src_c_kyc_decision.back_to_pending", hint: "src_c_kyc_decision.undoes_a_decision_made_in_error" },
] as const;

/**
 * Deciding whether somebody may earn.
 *
 * The reason is required for everything except an approval, because every
 * other decision is one the driver has to be told about and the backend
 * refuses a bare refusal. The decision is not applied optimistically: the page
 * re-reads the driver from the API, so what is on screen afterwards is what
 * was actually recorded.
 */
export function KycDecision({
  driverId,
  current,
  hasDocuments,
}: {
  driverId: string;
  current: string;
  hasDocuments: boolean;
}) {
  const t = useT();
  const [state, submit, pending] = useActionState(decideKyc, null);
  const [keptRef, keptSubmit] = useKeptForm(submit, state);
  // Nothing is chosen in advance: one click used to approve a driver nobody
  // had checked (audit AP-02).
  const [decision, setDecision] = useState("");

  const chosen = DECISIONS.find((option) => option.value === decision);

  return (
    <Card title={t("src_c_kyc_decision.verification_decision")}>
      <p className="text-sm text-black/60">
        {t("src_c_kyc_decision.currently")} <span className="font-medium">{current}</span>.
      </p>

      <form ref={keptRef} onSubmit={keptSubmit} className="mt-3 space-y-3">
        <input type="hidden" name="driver" value={driverId} />

        <div>
          <label htmlFor="decision" className="block text-sm font-medium">
            {t("src_c_kyc_decision.decision")}
          </label>
          <select
            id="decision"
            name="decision"
            value={decision}
            onChange={(event) => setDecision(event.target.value)}
            className="mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm"
          >
            <option value="" disabled>
              {t("kyc.choose")}
            </option>
            {DECISIONS.filter((option) => kycAllowedNext(current).includes(option.value)).map((option) => (
              <option key={option.value} value={option.value} disabled={option.value === "approved" && !hasDocuments}>
                {t(option.label)}
              </option>
            ))}
          </select>
          {chosen && <p className="mt-1 text-xs text-black/65">{t(chosen.hint)}</p>}
        </div>

        <div>
          <label htmlFor="reason" className="block text-sm font-medium">
            Reason {kycNeedsReason(decision) ? null : <span className="text-black/65">{t("src_c_restaurant_status.optional")}</span>}
          </label>
          <input
            id="reason"
            name="reason"
            required={kycNeedsReason(decision)}
            placeholder={t("src_c_kyc_decision.shown_to_the_driver_and_kept_in_the_audi")}
            className="mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm"
          />
        </div>

        {state && !state.ok && <ErrorPanel title={t("src_c_kyc_decision.not_recorded")} detail={state.message} />}
        {state?.ok && (
          <p role="status" className="text-sm font-medium text-emerald-800">
            {state.message}
          </p>
        )}

        {decision === "" ? (
          <p className="text-sm text-black/60">{t("kyc.chooseFirst")}</p>
        ) : (
        <ConfirmSubmit
          label={t("src_c_kyc_decision.record_decision")}
          pendingLabel={t("src_c_kyc_decision.recording")}
          pending={pending}
          className="rounded-xl bg-primary px-4 py-2 text-sm font-semibold text-on-primary disabled:opacity-60"
        />
        )}
      </form>
    </Card>
  );
}
