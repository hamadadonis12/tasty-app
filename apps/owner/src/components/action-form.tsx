"use client";

import { useActionState } from "react";

import { useT } from "@/components/i18n-provider";
import type { FormResult } from "@/lib/catalogue-actions";

type Action = (state: FormResult | null, form: FormData) => Promise<FormResult>;

/**
 * A form posted to one server action, with its answer shown beside it - so a
 * change never fails silently (audits G-111, G-125, G-123).
 */
export function ActionForm({
  action,
  submitLabel,
  children,
  quiet = false,
  className = "flex flex-wrap items-end gap-2 text-sm",
}: {
  action: Action;
  submitLabel: string;
  children?: React.ReactNode;
  quiet?: boolean;
  className?: string;
}) {
  const t = useT();
  const [state, submit, pending] = useActionState(action, null);

  return (
    <form action={submit} className={className}>
      {children}
      <button
        type="submit"
        disabled={pending}
        className={`min-h-11 rounded-xl px-4 text-sm font-semibold disabled:opacity-60 ${quiet ? "border border-black/15 bg-white" : "bg-primary text-on-primary"}`}
      >
        {pending ? t("common.saving") : submitLabel}
      </button>
      {state && (
        <p role="status" className={state.ok ? "basis-full text-sm text-emerald-800" : "basis-full text-sm text-red-800"}>
          {state.message}
        </p>
      )}
    </form>
  );
}
