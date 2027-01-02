"use client";

import { startTransition, useActionState, useEffect, useRef } from "react";

import { DateField, DateTimeField, TimeField } from "@/components/date-time-fields";
import { useT } from "@/components/i18n-provider";
import type { OperationResult } from "@/lib/operations-actions";

type Action = (state: OperationResult | null, form: FormData) => Promise<OperationResult>;

/**
 * A form posted to one server action, with its answer shown beside it.
 *
 * Every change on the operations pages goes through this, so each one shows
 * "Saving…" while it runs and says plainly whether it worked - never a silent
 * failure that leaves the page looking as if the change went through.
 */
export function ActionForm({
  action,
  submitLabel,
  children,
  tone = "primary",
  className = "flex flex-wrap items-end gap-2 text-sm",
}: {
  action: Action;
  submitLabel: string;
  children?: React.ReactNode;
  /** "send": the orange Send of a reply box (portal redesign). */
  tone?: "primary" | "danger" | "quiet" | "send";
  className?: string;
}) {
  const t = useT();
  const [state, submit, pending] = useActionState(action, null);
  const formRef = useRef<HTMLFormElement>(null);

  // Cleared only after it worked (staging report, R4): see keepValuesOnError.
  useEffect(() => {
    if (state?.ok) formRef.current?.reset();
  }, [state]);
  const button = {
    primary: "bg-primary text-on-primary",
    danger: "bg-red-700 text-white",
    quiet: "border border-black/20 bg-surface text-black",
    send: "!h-11 !rounded-[12px] !px-4 !text-[13px] !font-extrabold bg-[#ff9930] text-[#141414]",
  }[tone];

  return (
    <form ref={formRef} onSubmit={keepValuesOnError(submit)} className={className}>
      {children}
      <button type="submit" disabled={pending} className={`rounded-lg px-3 py-1.5 text-xs font-semibold disabled:opacity-60 ${button}`}>
        {pending ? t("common.saving") : submitLabel}
      </button>
      {state && (
        <p role="status" className={state.ok ? "basis-full text-xs text-emerald-800" : "basis-full text-xs text-red-800"}>
          {state.message}
        </p>
      )}
    </form>
  );
}

/** A labelled input, the shape every operations form uses. */
export function Field({
  label,
  name,
  type = "text",
  defaultValue,
  required,
  placeholder,
  step,
  className = "",
}: {
  label: string;
  name: string;
  type?: string;
  defaultValue?: string | number;
  required?: boolean;
  placeholder?: string;
  step?: string;
  className?: string;
}) {
  // Dates and times always show the day first and the 24-hour clock,
  // whatever the computer's region is set to.
  const dated = { date: DateField, time: TimeField, "datetime-local": DateTimeField }[type];
  if (dated) {
    const Dated = dated;
    return (
      <label className={`flex flex-col gap-1 text-xs ${className}`}>
        <span className="text-black/65">{label}</span>
        <Dated name={name} defaultValue={defaultValue === undefined ? undefined : String(defaultValue)} required={required} aria-label={label} />
      </label>
    );
  }
  if (type === "textarea") {
    return (
      <label className={`flex flex-col gap-1 text-xs ${className}`}>
        <span className="text-black/65">{label}</span>
        <textarea name={name} defaultValue={defaultValue} required={required} placeholder={placeholder} rows={4} className="rounded-lg border border-black/20 px-3 py-2 text-sm leading-5" />
      </label>
    );
  }
  return (
    <label className={`flex flex-col text-xs ${className}`}>
      <span className="text-black/65">{label}</span>
      <input
        name={name}
        type={type}
        defaultValue={defaultValue}
        required={required}
        placeholder={placeholder}
        step={step}
        className="rounded-lg border border-black/20 px-2 py-1 text-sm"
      />
    </label>
  );
}

export function Choice({
  label,
  name,
  options,
  defaultValue,
}: {
  label: string;
  name: string;
  options: { value: string; label: string }[];
  defaultValue?: string;
}) {
  return (
    <label className="flex flex-col text-xs">
      <span className="text-black/65">{label}</span>
      <select name={name} defaultValue={defaultValue} className="rounded-lg border border-black/20 px-2 py-1 text-sm">
        {options.map((o) => (
          <option key={o.value} value={o.value}>
            {o.label}
          </option>
        ))}
      </select>
    </label>
  );
}

/**
 * Submit a form to a server action without the browser clearing it.
 *
 * A form whose `action` is a server action is reset by React as soon as the
 * action finishes, whatever it answered - so after a refusal ("150% is too
 * much") every field was empty and the retry failed with "The code field is
 * required" (staging report, R4). Submitting through onSubmit keeps what was
 * typed; the form clears itself only when the answer says it worked.
 */
export function keepValuesOnError(dispatch: (form: FormData) => void): (event: React.FormEvent<HTMLFormElement>) => void {
  return (event) => {
    event.preventDefault();
    const submitter = (event.nativeEvent as SubmitEvent).submitter ?? null;
    let data: FormData;
    try {
      data = new FormData(event.currentTarget, submitter);
    } catch {
      data = new FormData(event.currentTarget);
    }
    startTransition(() => dispatch(data));
  };
}

/**
 * keepValuesOnError for a form with its own useActionState: what was typed
 * stays after a refusal, and the form clears once the answer says it worked.
 */
export function useKeptForm(dispatch: (form: FormData) => void, state: { ok: boolean } | null) {
  const ref = useRef<HTMLFormElement>(null);

  useEffect(() => {
    if (state?.ok) ref.current?.reset();
  }, [state]);

  return [ref, keepValuesOnError(dispatch)] as const;
}
