"use client";

import { useState } from "react";

import { useT } from "@/components/i18n-provider";

/**
 * A submit button that asks once before it acts (audit AP-03).
 *
 * Cancelling a delivery, suspending a restaurant, rejecting a driver or
 * stopping a promotion used to happen on the first click. The first click
 * now only arms the button; the second, on "Yes, …", submits.
 *
 * It stays armed until the person answers - "Yes" or "Keep as is", or Escape -
 * (staging report, finding 15). It used to close by itself after eight
 * seconds with no countdown, so someone still reading what they were about
 * to approve lost the question.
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
    <div
      className="flex flex-wrap gap-2"
      onKeyDown={(event) => {
        if (event.key === "Escape") setArmed(false);
      }}
    >
      <button type="submit" className={className}>
        {t("confirm.yes", { action: label })}
      </button>
      <button type="button" onClick={() => setArmed(false)} className="rounded-xl border border-black/20 px-3 py-1 text-sm">
        {t("confirm.no")}
      </button>
    </div>
  );
}
