"use client";

import { useActionState } from "react";

import type { OpsResult } from "@/lib/operations-actions";
import { ConfirmSubmit } from "@/components/confirm-submit";
import { ErrorPanel } from "./ui";
import { useT } from "@/components/i18n-provider";

/**
 * One small form posting to one server action, showing what came back.
 *
 * Used by the pricing, risk, applications, documents and failed-delivery
 * screens: each decision is a form with its own fields and one button.
 * `confirm` arms the button first (audit AP-03) for anything that acts on a
 * customer, a driver or a restaurant.
 */
export function ActionForm({
  action,
  label,
  children,
  confirm = false,
  danger = false,
  className = "space-y-2",
}: {
  action: (state: OpsResult | null, form: FormData) => Promise<OpsResult>;
  label: string;
  children?: React.ReactNode;
  confirm?: boolean;
  danger?: boolean;
  className?: string;
}) {
  const t = useT();
  const [state, submit, pending] = useActionState(action, null);
  const buttonClass = `rounded-xl px-3 py-2 text-sm font-semibold disabled:opacity-60 ${
    danger ? "bg-red-700 text-white" : "bg-ink text-white"
  }`;

  return (
    <form action={submit} className={className}>
      {children}

      {confirm ? (
        <ConfirmSubmit label={label} pendingLabel={t("ops.working")} pending={pending} className={buttonClass} />
      ) : (
        <button type="submit" disabled={pending} className={buttonClass}>
          {pending ? t("ops.working") : label}
        </button>
      )}

      {state && !state.ok && <ErrorPanel title={t("ops.notDone")} detail={state.message} />}
      {state?.ok && (
        <p role="status" className="text-sm font-medium text-emerald-800">
          {state.message}
        </p>
      )}
    </form>
  );
}
