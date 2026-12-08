"use client";

import { useActionState } from "react";

import { useT } from "@/components/i18n-provider";
import { fillFormId } from "@/lib/form-id";
import { resumeBroadcast } from "@/lib/support-actions";

/**
 * "Carry on sending" for a message that stopped part way (review M1): it
 * continues from the last person reached, so nobody gets it twice.
 */
export function ResumeBroadcast({ broadcastId }: { broadcastId: string }) {
  const t = useT();
  const [state, submit, pending] = useActionState(resumeBroadcast, null);

  return (
    <form action={submit} className="mt-1 text-xs">
      <input type="hidden" name="broadcast" value={broadcastId} />
      <input type="hidden" name="form_id" defaultValue="" ref={fillFormId} />
      <button type="submit" disabled={pending} className="rounded-lg border border-black/20 bg-white px-2 py-1 font-medium">
        {pending ? t("messages.sending") : t("messages.resume")}
      </button>
      {state && <p className={state.ok ? "text-emerald-800" : "text-red-800"}>{state.message}</p>}
    </form>
  );
}
