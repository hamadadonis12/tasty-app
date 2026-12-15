"use client";

import { useEffect, useId, useRef } from "react";

import { Icon } from "@/components/icons";
import { useT } from "@/components/i18n-provider";

/**
 * A panel that slides in from the right over the page, for the details of one
 * row (a dish, a statement) so the person never loses their place in the list.
 *
 * Escape, the close button and a click on the dimmed page close it. Focus goes
 * into the sheet when it opens and back to what opened it when it closes.
 * When something in the sheet is not saved (any element marked
 * `data-unsaved="true"`, as the branch switcher also checks), closing asks
 * first. Full width on a phone.
 */
export function SideSheet({
  open,
  title,
  detail,
  onClose,
  children,
  footer,
}: {
  open: boolean;
  title: React.ReactNode;
  detail?: React.ReactNode;
  onClose: () => void;
  children: React.ReactNode;
  footer?: React.ReactNode;
}) {
  const t = useT();
  const titleId = useId();
  const panel = useRef<HTMLDivElement>(null);
  const opener = useRef<Element | null>(null);
  const close = useRef(onClose);

  useEffect(() => {
    close.current = onClose;
  }, [onClose]);

  function requestClose() {
    const unsaved = panel.current?.querySelector("[data-unsaved='true']");
    if (unsaved && !window.confirm(t("sheet.unsavedConfirm"))) return;
    close.current();
  }

  // Kept in a ref so the key handler below always sees the latest one.
  const requestCloseRef = useRef(requestClose);
  useEffect(() => {
    requestCloseRef.current = requestClose;
  });

  useEffect(() => {
    if (!open) return;
    opener.current = document.activeElement;
    panel.current?.focus();

    const onKey = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        event.preventDefault();
        requestCloseRef.current();
      }
      if (event.key === "Tab" && panel.current) {
        // Keep Tab inside the sheet while it is open.
        const focusable = panel.current.querySelectorAll<HTMLElement>(
          'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])',
        );
        if (focusable.length === 0) return;
        const first = focusable[0];
        const last = focusable[focusable.length - 1];
        if (event.shiftKey && document.activeElement === first) {
          event.preventDefault();
          last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
          event.preventDefault();
          first.focus();
        }
      }
    };
    document.addEventListener("keydown", onKey);
    const overflow = document.body.style.overflow;
    document.body.style.overflow = "hidden";

    return () => {
      document.removeEventListener("keydown", onKey);
      document.body.style.overflow = overflow;
      (opener.current as HTMLElement | null)?.focus?.();
    };
  }, [open]);

  if (!open) return null;

  return (
    <div className="fixed inset-0 z-50 print:hidden">
      <button
        type="button"
        tabIndex={-1}
        aria-label={t("sheet.close")}
        onClick={requestClose}
        className="tl-fade-in absolute inset-0 h-full w-full cursor-default bg-[#17201b]/40"
      />
      <div
        ref={panel}
        role="dialog"
        aria-modal="true"
        aria-labelledby={titleId}
        tabIndex={-1}
        className="tl-sheet-in absolute inset-y-0 right-0 flex w-full flex-col bg-surface shadow-lg outline-none sm:inset-y-2 sm:right-2 sm:w-[min(32rem,calc(100vw-1rem))] sm:rounded-sheet sm:border sm:border-line"
      >
        <header className="flex items-start gap-3 border-b border-line px-5 py-4">
          <div className="min-w-0 flex-1">
            <h2 id={titleId} className="font-display text-xl font-semibold leading-tight text-ink">
              {title}
            </h2>
            {detail && <div className="mt-1 text-sm text-ink-muted">{detail}</div>}
          </div>
          <button
            type="button"
            onClick={requestClose}
            aria-label={t("sheet.close")}
            className="-mr-2 inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-control text-ink-muted hover:bg-muted hover:text-ink"
          >
            <Icon name="close" />
          </button>
        </header>
        <div className="flex-1 overflow-y-auto overscroll-contain px-5 py-4">{children}</div>
        {footer && <footer className="border-t border-line px-5 py-3">{footer}</footer>}
      </div>
    </div>
  );
}

/** One titled part of a sheet: Details, Options, Photo. */
export function SheetSection({ title, detail, children }: { title: string; detail?: React.ReactNode; children: React.ReactNode }) {
  return (
    <section className="border-b border-line py-5 first:pt-1 last:border-b-0">
      <h3 className="text-[0.9375rem] font-semibold text-ink">{title}</h3>
      {detail && <p className="mt-0.5 text-sm text-ink-muted">{detail}</p>}
      <div className="mt-3">{children}</div>
    </section>
  );
}
