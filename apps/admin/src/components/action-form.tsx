"use client";

import { useActionState } from "react";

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
  tone?: "primary" | "danger" | "quiet";
  className?: string;
}) {
  const t = useT();
  const [state, submit, pending] = useActionState(action, null);
  const button = {
    primary: "bg-primary text-on-primary",
    danger: "bg-red-700 text-white",
    quiet: "border border-black/20 bg-surface text-black",
  }[tone];

  return (
    <form action={submit} className={className}>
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
