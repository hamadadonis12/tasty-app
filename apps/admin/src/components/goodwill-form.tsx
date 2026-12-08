"use client";

import { useActionState } from "react";

import { ConfirmSubmit } from "@/components/confirm-submit";
import { useT } from "@/components/i18n-provider";
import { giveGoodwill, type SupportResult } from "@/lib/support-actions";
import { fillFormId } from "@/lib/form-id";


type Round = { result: SupportResult | null; round: number };
/**
 * Goodwill points for one customer (tracker G-129).
 *
 * Asks once before giving. The form carries an id of its own, so a double
 * click gives once; after a gift the form is cleared with a new id, ready
 * for a separate one.
 */
export function GoodwillForm({ customerId, maxPerGrant, left }: { customerId: string; maxPerGrant: number; left: number }) {
  const t = useT();
  // A successful gift counts a round, which draws a fresh form (and id).
  const [{ result: state, round }, submit, pending] = useActionState(
    async (previous: Round, form: FormData): Promise<Round> => {
      const result = await giveGoodwill(previous.result, form);
      return { result, round: previous.round + (result.ok ? 1 : 0) };
    },
    { result: null, round: 0 } as Round,
  );

  return (
    <form key={round} action={submit} className="flex flex-wrap items-end gap-2 text-sm">
      <input type="hidden" name="customer" value={customerId} />
      <input type="hidden" name="form_id" defaultValue="" ref={fillFormId} />
      <label className="block">
        <span className="text-black/60">{t("customers.points")}</span>
        <input
          name="points"
          type="number"
          min={1}
          max={Math.max(1, Math.min(maxPerGrant, left))}
          required
          className="mt-1 block w-32 rounded-lg border border-black/15 px-3 py-1.5"
        />
      </label>
      <label className="block min-w-64 flex-1">
        <span className="text-black/60">{t("customers.goodwillWhy")}</span>
        <input
          name="reason"
          required
          minLength={5}
          maxLength={255}
          placeholder={t("customers.goodwillWhyHint")}
          className="mt-1 block w-full rounded-lg border border-black/15 px-3 py-1.5"
        />
      </label>
      <ConfirmSubmit
        label={t("customers.give")}
        pendingLabel={t("src_c_delivery_controls.working")}
        pending={pending}
        className="rounded-xl bg-ink px-3 py-1.5 font-semibold text-white"
      />
      <p className="basis-full text-xs text-black/65">{t("customers.goodwillLimits", { max: maxPerGrant, left })}</p>
      {state && (
        <p role="status" className={`basis-full ${state.ok ? "text-emerald-800" : "text-red-800"}`}>
          {state.message}
        </p>
      )}
    </form>
  );
}
