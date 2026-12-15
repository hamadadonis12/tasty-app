"use client";

import { useState } from "react";

import { useT } from "@/components/i18n-provider";

/**
 * A button that asks on the page before it acts: the first press shows the
 * plain question as a red button and a Cancel beside it (the way removing a
 * dish already asks), instead of the browser's own pop-up, which looks like
 * another website talking and cannot be translated or styled.
 */
export function ConfirmButton({
  label,
  confirmLabel,
  onConfirm,
  disabled = false,
  className = "inline-flex min-h-10 items-center rounded-control px-3 text-sm font-medium text-danger hover:bg-danger-soft disabled:opacity-40",
}: {
  label: string;
  confirmLabel: string;
  onConfirm: () => void;
  disabled?: boolean;
  className?: string;
}) {
  const t = useT();
  const [asking, setAsking] = useState(false);

  if (!asking) {
    return (
      <button type="button" disabled={disabled} onClick={() => setAsking(true)} className={className}>
        {label}
      </button>
    );
  }

  return (
    <span className="inline-flex flex-wrap items-center gap-2">
      <button
        type="button"
        disabled={disabled}
        onClick={() => {
          setAsking(false);
          onConfirm();
        }}
        className="min-h-10 rounded-control bg-danger px-4 text-sm font-semibold text-surface disabled:opacity-40"
      >
        {confirmLabel}
      </button>
      <button type="button" onClick={() => setAsking(false)} className="min-h-10 rounded-control px-3 text-sm font-medium text-ink-muted hover:bg-muted">
        {t("common.cancel")}
      </button>
    </span>
  );
}
