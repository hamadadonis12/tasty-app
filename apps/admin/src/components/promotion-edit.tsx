"use client";

import { useActionState } from "react";

import { updatePromotion } from "@/lib/actions";
import { toKinshasaInput } from "@/lib/kinshasa-time";
import { useT } from "@/components/i18n-provider";
import { useKeptForm } from "@/components/action-form";
import { DateTimeField } from "@/components/date-time-fields";

/**
 * Change a running or scheduled promotion's priority and dates (audit AP-13).
 * The API refuses an end before the start and any change to a finished one.
 */
export function PromotionEdit({
  promotionId,
  priority,
  startsAt,
  endsAt,
  finished,
}: {
  promotionId: string;
  priority: number;
  startsAt: string | null;
  endsAt: string | null;
  finished: boolean;
}) {
  const t = useT();
  const [state, submit, pending] = useActionState(updatePromotion, null);
  const [keptRef, keptSubmit] = useKeptForm(submit, state);

  if (finished) return null;

  return (
    <details className="text-xs">
      <summary className="cursor-pointer py-1 font-medium underline">{t("promotions.edit")}</summary>
      <form ref={keptRef} onSubmit={keptSubmit} className="mt-2 space-y-2">
        <input type="hidden" name="promotion" value={promotionId} />
        {/* What the boxes started with: an untouched time is not sent (G-164). */}
        <input type="hidden" name="original_starts_at" value={startsAt ?? ""} />
        <input type="hidden" name="original_ends_at" value={endsAt ?? ""} />
        <label className="block">
          {t("src_c_promotion_create.priority")}
          <input
            name="priority"
            type="number"
            min={0}
            max={1000}
            defaultValue={priority}
            className="mt-1 block w-24 rounded-lg border border-black/20 px-2 py-1"
          />
        </label>
        <label className="block">
          {t("promotions.startsAt")}
          <DateTimeField
            name="starts_at"
            defaultValue={toKinshasaInput(startsAt)}
            className="mt-1 block rounded-lg border border-black/20 px-2 py-1"
          />
        </label>
        <label className="block">
          {t("promotions.endsAt")}
          <DateTimeField
            name="ends_at"
            defaultValue={toKinshasaInput(endsAt)}
            className="mt-1 block rounded-lg border border-black/20 px-2 py-1"
          />
        </label>
        <button
          type="submit"
          disabled={pending}
          className="rounded-lg bg-primary px-3 py-1.5 font-semibold text-on-primary disabled:opacity-60"
        >
          {pending ? t("common.saving") : t("common.save")}
        </button>
        {state && (
          <p role="status" className={state.ok ? "text-emerald-800" : "text-red-800"}>
            {state.message}
          </p>
        )}
      </form>
    </details>
  );
}
