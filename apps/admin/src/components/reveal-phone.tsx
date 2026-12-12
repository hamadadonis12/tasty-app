"use client";

import { useActionState } from "react";

import { useT } from "@/components/i18n-provider";
import { revealPhone, type RevealResult, type RevealTarget } from "@/lib/contact-actions";

/**
 * A phone number shown masked ("••••••••4567"), with a "Show number" button
 * for administrators allowed to see it in full. The full number comes from
 * its own API request, which checks the permission and is audited; it is
 * never in the page until the button is pressed.
 */
export function RevealPhone({
  masked,
  target,
  id,
  allowed,
  action = revealPhone,
}: {
  masked: string | null;
  target: RevealTarget;
  id: string;
  allowed: boolean;
  action?: (state: RevealResult | null, form: FormData) => Promise<RevealResult>;
}) {
  const t = useT();
  const [state, submit, pending] = useActionState(action, null);

  if (masked === null) return <span>—</span>;

  if (state?.ok && state.phone) {
    return (
      <a href={`tel:${state.phone}`} className="tabular-nums underline">
        {state.phone}
      </a>
    );
  }

  return (
    <span className="inline-flex flex-wrap items-center gap-2">
      <span className="tabular-nums">{masked}</span>
      {allowed && (
        <form action={submit} className="inline">
          <input type="hidden" name="target" value={target} />
          <input type="hidden" name="id" value={id} />
          <button
            type="submit"
            disabled={pending}
            title={t("contact.revealAudited")}
            className="rounded border border-black/20 bg-surface px-2 py-0.5 text-xs font-medium disabled:opacity-60"
          >
            {t("contact.reveal")}
          </button>
        </form>
      )}
      {state && !state.ok && <span className="text-xs text-red-800">{state.message}</span>}
    </span>
  );
}
