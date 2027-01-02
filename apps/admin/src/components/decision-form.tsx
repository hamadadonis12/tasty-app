"use client";

import { useActionState, useEffect, useRef } from "react";

import type { OpsResult } from "@/lib/decision-actions";
import { keepValuesOnError } from "@/components/action-form";
import { ConfirmSubmit } from "@/components/confirm-submit";
import { ErrorPanel } from "./ui";
import { useT } from "@/components/i18n-provider";
import { randomId } from "@/lib/random-id";

/**
 * One small form posting to one server action, showing what came back.
 *
 * Used by the pricing, risk, applications, documents and failed-delivery
 * screens: each decision is a form with its own fields and one button.
 * `confirm` arms the button first (audit AP-03) for anything that acts on a
 * customer, a driver or a restaurant.
 */
export function DecisionForm({
  action,
  label,
  children,
  confirm = false,
  danger = false,
  className = "space-y-2",
  id,
  buttonClassName,
  noButton = false,
}: {
  action: (state: OpsResult | null, form: FormData) => Promise<OpsResult>;
  label: string;
  children?: React.ReactNode;
  confirm?: boolean;
  danger?: boolean;
  className?: string;
  /** So fields elsewhere on the page can belong to it (form="…"). */
  id?: string;
  /** The button's look, when the page's design asks for another. */
  buttonClassName?: string;
  /** The button is elsewhere on the page (a submit button with form="…"). */
  noButton?: boolean;
}) {
  const t = useT();
  /*
   * One id per action, sent as `form_id` for the duplicate-protection key
   * (review of PR #60): a double click, or a click queued while the first
   * is on its way, carries the same id, so the API acts once. Once an
   * action has worked the id is dropped, so the next one - a second
   * rotation, a second resend - is a new request. After a failure it is
   * kept: trying again is the same action.
   */
  const actionId = useRef<string | null>(null);
  const [state, submit, pending] = useActionState(async (previous: OpsResult | null, form: FormData) => {
    const result = await action(previous, form);
    if (result.ok) actionId.current = null;
    return result;
  }, null);
  const send = (form: FormData) => {
    actionId.current ??= randomId();
    form.set("form_id", actionId.current);
    submit(form);
  };
  // What was typed stays after a refusal; cleared once it worked (R4).
  const formRef = useRef<HTMLFormElement>(null);
  useEffect(() => {
    if (state?.ok) formRef.current?.reset();
  }, [state]);
  const buttonClass = buttonClassName ?? `rounded-xl px-3 py-2 text-sm font-semibold disabled:opacity-60 ${
    danger ? "border border-red-700 bg-white text-red-700 hover:bg-red-50" : "bg-primary text-on-primary"
  }`;

  return (
    <form id={id} ref={formRef} onSubmit={(event) => keepValuesOnError(send)(event)} className={className}>
      {children}

      {noButton ? null : confirm ? (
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

