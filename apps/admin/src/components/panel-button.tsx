"use client";

import { useEffect, useId, useRef, useState } from "react";

import { useT } from "@/components/i18n-provider";

/**
 * A button that opens a form in a panel from the right (invite someone, new
 * role), so a page stays a list and the form only shows when it is wanted.
 * Escape, the close button and a click on the dimmed page close it; focus
 * goes into the panel and back to the button. Full width on a phone.
 */
export function PanelButton({
  label,
  title,
  detail,
  children,
  quiet = false,
}: {
  label: string;
  title: string;
  detail?: string;
  children: React.ReactNode;
  quiet?: boolean;
}) {
  const t = useT();
  const [open, setOpen] = useState(false);
  const titleId = useId();
  const panel = useRef<HTMLDivElement>(null);
  const button = useRef<HTMLButtonElement>(null);

  useEffect(() => {
    if (!open) return;
    panel.current?.focus();
    const opener = button.current;
    const onKey = (event: KeyboardEvent) => {
      if (event.key === "Escape") setOpen(false);
    };
    window.addEventListener("keydown", onKey);
    return () => {
      window.removeEventListener("keydown", onKey);
      opener?.focus();
    };
  }, [open]);

  return (
    <>
      <button
        ref={button}
        type="button"
        onClick={() => setOpen(true)}
        className={
          quiet
            ? "inline-flex min-h-9 items-center rounded-lg border border-line-strong bg-surface px-3 py-2 text-sm font-medium text-ink hover:bg-muted"
            : "inline-flex min-h-9 items-center rounded-lg bg-primary px-3 py-2 text-sm font-semibold text-on-primary shadow-sm"
        }
      >
        {label}
      </button>
      {/* Kept on the page while closed, so a half-filled form is still there when reopened. */}
      <div
        hidden={!open}
        className="fixed inset-0 z-50"
        role="dialog"
        aria-modal="true"
        aria-labelledby={titleId}
      >
        <button
          type="button"
          aria-label={t("cancel.close")}
          onClick={() => setOpen(false)}
          className="absolute inset-0 bg-black/30"
        />
        <div
          ref={panel}
          tabIndex={-1}
          className="absolute inset-y-0 right-0 flex w-full max-w-[520px] flex-col bg-white shadow-2xl outline-none"
        >
          <div className="flex items-start gap-3 border-b border-line px-6 py-5">
            <div className="min-w-0 flex-1">
              <h2
                id={titleId}
                className="m-0 text-[20px] font-extrabold tracking-[-0.3px]"
              >
                {title}
              </h2>
              {detail && (
                <p className="m-0 mt-1 text-[13px] text-ink-muted">{detail}</p>
              )}
            </div>
            <button
              type="button"
              onClick={() => setOpen(false)}
              aria-label={t("cancel.close")}
              className="tl-btn-quiet !h-9 !w-9 !rounded-full !p-0"
            >
              ×
            </button>
          </div>
          <div className="flex-1 overflow-y-auto px-6 py-5">{children}</div>
        </div>
      </div>
    </>
  );
}
