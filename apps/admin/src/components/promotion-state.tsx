"use client";

import { useActionState } from "react";

import { changePromotionState } from "@/lib/actions";
import { promotionMoves } from "@/lib/rules";
import { ConfirmSubmit } from "@/components/confirm-submit";
import { useT } from "@/components/i18n-provider";

/** Only the moves the backend will accept — the rule lives in `lib/rules`. */
export function PromotionState({
  promotionId,
  current,
}: {
  promotionId: string;
  current: string;
}) {
  const t = useT();
  const [state, submit, pending] = useActionState(changePromotionState, null);

  const options = promotionMoves(current);

  if (options.length === 0) {
    return <span className="text-xs text-black/65">{t("src_c_promotion_state.no_further_changes")}</span>;
  }

  return (
    <div className="space-y-1">
      {options.map((option) => (
        <form key={option.value} action={submit}>
          <input type="hidden" name="promotion" value={promotionId} />
          <input type="hidden" name="state" value={option.value} />
          <ConfirmSubmit
            label={t(option.label)}
            pendingLabel={t(option.label)}
            pending={pending}
            className="rounded-lg border border-black/20 px-2 py-1 text-xs font-medium disabled:opacity-60"
          />
        </form>
      ))}

      {state && !state.ok && <p className="text-xs text-red-800">{state.message}</p>}
    </div>
  );
}
