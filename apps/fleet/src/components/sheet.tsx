"use client";

import { useEffect, useRef, useState } from "react";

import { useT } from "./i18n";

/**
 * A small dialog over the page (the browser's own <dialog>, so focus,
 * Escape and the backdrop behave as people expect).
 */
export function Sheet({
  open,
  title,
  intro,
  onClose,
  children,
}: {
  open: boolean;
  title: string;
  intro?: string;
  onClose: () => void;
  children: React.ReactNode;
}) {
  const ref = useRef<HTMLDialogElement>(null);
  const t = useT();

  useEffect(() => {
    const dialog = ref.current;
    if (dialog === null) return;
    if (open && !dialog.open) dialog.showModal();
    if (!open && dialog.open) dialog.close();
  }, [open]);

  return (
    <dialog ref={ref} className="sheet" onClose={onClose} aria-labelledby="sheet-title">
      <div className="mb-4 flex items-start gap-3">
        <div className="flex-1">
          <h2 id="sheet-title" className="display m-0 text-[20px] text-strong">
            {title}
          </h2>
          {intro && <p className="mt-1.5 mb-0 text-[13px] leading-relaxed text-ink-2">{intro}</p>}
        </div>
        <button type="button" className="btn btn-sm" onClick={onClose} aria-label={t("common.close")}>
          ✕
        </button>
      </div>
      {children}
    </dialog>
  );
}

/** A form's answer: green when it worked, red with the API's sentence when not. */
export function Notice({ result }: { result: { ok: boolean; message: string | null } | null }) {
  if (result === null || result.message === null) return null;
  return (
    <p role={result.ok ? "status" : "alert"} className={`notice ${result.ok ? "notice-ok" : "notice-error"} m-0`}>
      {result.message}
    </p>
  );
}

/** Asks for a reason before an action that needs one (pause, let go, hand back). */
export function ReasonForm({
  submitLabel,
  danger,
  onSubmit,
}: {
  submitLabel: string;
  danger?: boolean;
  onSubmit: (reason: string) => Promise<{ ok: boolean; message: string | null }>;
}) {
  const t = useT();
  const [result, setResult] = useState<{ ok: boolean; message: string | null } | null>(null);
  const [pending, setPending] = useState(false);

  return (
    <form
      className="flex flex-col gap-4"
      onSubmit={async (event) => {
        event.preventDefault();
        const reason = String(new FormData(event.currentTarget).get("reason") ?? "").trim();
        setPending(true);
        setResult(await onSubmit(reason));
        setPending(false);
      }}
    >
      <label className="field">
        {t("common.reason")}
        <input name="reason" className="input" required minLength={3} maxLength={500} autoFocus />
      </label>
      <Notice result={result} />
      <button type="submit" className={`btn ${danger ? "btn-danger" : "btn-primary"}`} disabled={pending}>
        {pending ? t("common.saving") : submitLabel}
      </button>
    </form>
  );
}
