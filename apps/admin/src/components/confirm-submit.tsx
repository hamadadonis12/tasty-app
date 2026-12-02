"use client";

import { useEffect, useState } from "react";

import { useT } from "@/components/i18n-provider";

/**
 * A submit button that asks once before it acts (audit AP-03).
 *
 * Cancelling a delivery, suspending a restaurant, rejecting a driver or
 * stopping a promotion used to happen on the first click. The first click
 * now only arms the button; the second, on "Yes, …", submits. It disarms by
 * itself after a few seconds so a stray click later does nothing.
 */
export function ConfirmSubmit({
  label,
  pendingLabel,
  pending,
  className,
}: {
  label: string;
  pendingLabel: string;
  pending: boolean;
  className: string;
}) {
  const t = useT();
  const [armed, setArmed] = useState(false);

  useEffect(() => {
    if (!armed) return;
    const timer = setTimeout(() => setArmed(false), 8_000);
    return () => clearTimeout(timer);
  }, [armed]);

  if (pending) {
    return (
      <button type="button" disabled className={className}>
        {pendingLabel}
      </button>
    );
  }

  if (!armed) {
    return (
      <button type="button" onClick={() => setArmed(true)} className={className}>
        {label}
      </button>
    );
  }

  return (
    <div className="flex flex-wrap gap-2">
      <button type="submit" className={className}>
        {t("confirm.yes", { action: label })}
      </button>
      <button type="button" onClick={() => setArmed(false)} className="rounded-xl border border-black/20 px-3 py-1 text-sm">
        {t("confirm.no")}
      </button>
    </div>
  );
}
