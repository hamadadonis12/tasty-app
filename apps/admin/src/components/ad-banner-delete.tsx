"use client";

import { useActionState } from "react";

import { ConfirmSubmit } from "@/components/confirm-submit";
import { useT } from "@/components/i18n-provider";
import { deleteBanner } from "@/lib/ad-actions";

/** Delete a banner, after "Yes, delete". Its counts go with it; the audit log keeps the record. */
export function AdBannerDelete({ id }: { id: string }) {
  const t = useT();
  const [state, submit, pending] = useActionState(deleteBanner, null);

  return (
    <form action={submit} className="space-y-1">
      <input type="hidden" name="id" value={id} />
      <ConfirmSubmit
        label={t("ads.delete")}
        pendingLabel={t("common.saving")}
        pending={pending}
        className="rounded-lg bg-red-700 px-3 py-1.5 text-xs font-semibold text-white disabled:opacity-60"
      />
      {state && <p role="status" className={state.ok ? "text-xs text-emerald-800" : "text-xs text-red-800"}>{state.message}</p>}
    </form>
  );
}
