"use client";

import Link from "next/link";
import { useEffect, useRef, useState } from "react";

import { useT } from "@/components/i18n-provider";
import { Icon, type IconName } from "@/components/icons";

/**
 * A button in the top bar that opens a small panel under it. Closes on a
 * click elsewhere, on Escape, and when a link inside is followed.
 */
export function Popover({
  label,
  button,
  children,
  align = "right",
  width = "w-80",
  buttonClassName = "relative inline-flex min-h-11 items-center gap-2 rounded-lg px-2.5 text-sm font-medium text-black/70 hover:bg-muted hover:text-ink",
  up = false,
  boxClassName = "relative",
}: {
  label: string;
  button: React.ReactNode;
  /** The content, or a function given a way to close the popover. */
  children: React.ReactNode | ((close: () => void) => React.ReactNode);
  align?: "left" | "right";
  width?: string;
  buttonClassName?: string;
  /** Opens above the button (the side bar's person card). */
  up?: boolean;
  boxClassName?: string;
}) {
  const [open, setOpen] = useState(false);
  const box = useRef<HTMLDivElement>(null);

  useEffect(() => {
    if (!open) return;
    const onDown = (event: PointerEvent) => {
      if (box.current && !box.current.contains(event.target as Node)) setOpen(false);
    };
    const onKey = (event: KeyboardEvent) => {
      if (event.key === "Escape") setOpen(false);
    };
    window.addEventListener("pointerdown", onDown);
    window.addEventListener("keydown", onKey);
    return () => {
      window.removeEventListener("pointerdown", onDown);
      window.removeEventListener("keydown", onKey);
    };
  }, [open]);

  return (
    <div ref={box} className={boxClassName}>
      <button
        type="button"
        aria-label={label}
        aria-expanded={open}
        onClick={() => setOpen((v) => !v)}
        className={buttonClassName}
      >
        {button}
      </button>
      {open && (
        <div
          onClick={(event) => {
            if ((event.target as HTMLElement).closest("a")) setOpen(false);
          }}
          className={`absolute z-50 ${up ? "bottom-full mb-2" : "top-full mt-2"} ${width} max-w-[calc(100vw-1.5rem)] rounded-xl border border-line bg-surface p-2 shadow-lg ${
            align === "right" ? "right-0" : "left-0"
          }`}
        >
          {typeof children === "function" ? children(() => setOpen(false)) : children}
        </div>
      )}
    </div>
  );
}

export type Notice = { href: string; text: string; tone?: "attention" | "info" | "warn" };

const DOT = { attention: "bg-brand", info: "bg-sky-500", warn: "bg-amber-500" } as const;

/** The bell: how many things want someone, and a list of them. */
export function NotificationMenu({ notices, footer }: { notices: Notice[]; footer?: React.ReactNode }) {
  const t = useT();

  return (
    <Popover
      label={`${t("shell.notifications")}${notices.length ? ` (${notices.length})` : ""}`}
      buttonClassName="relative inline-flex h-[38px] w-[38px] items-center justify-center rounded-[10px] border border-[var(--kit-field-line)] bg-[var(--kit-field)] text-ink hover:bg-muted"
      button={
        <>
          <Icon name="bell" size={18} />
          {notices.length > 0 && (
            <span aria-hidden="true" className="absolute right-[7px] top-1.5 h-2 w-2 rounded-full border-2 border-[var(--kit-field)] bg-[#b3261e]" />
          )}
        </>
      }
    >
      <p className="px-2 pb-2 pt-1 text-xs font-medium text-black/60">{t("shell.notifications")}</p>
      {notices.length === 0 ? (
        <p className="px-2 py-4 text-center text-sm text-black/60">{t("shell.noNotifications")}</p>
      ) : (
        <ul className="space-y-0.5">
          {notices.map((notice) => (
            <li key={notice.href + notice.text}>
              <Link href={notice.href} className="flex min-h-11 items-start gap-3 rounded-lg px-2 py-2 text-sm hover:bg-muted">
                <span aria-hidden="true" className={`mt-1.5 h-2 w-2 shrink-0 rounded-full ${DOT[notice.tone ?? "info"]}`} />
                <span>{notice.text}</span>
              </Link>
            </li>
          ))}
        </ul>
      )}
      {footer && <div className="mt-1 border-t border-line pt-1">{footer}</div>}
    </Popover>
  );
}

/** Who is signed in, with the account links, language and sign out. */
export function UserMenu({
  name,
  detail,
  links,
  children,
}: {
  name: string;
  detail?: string;
  links: { href: string; label: string; icon: IconName }[];
  children?: React.ReactNode;
}) {
  const t = useT();
  const initials = name
    .split(/\s+/)
    .filter(Boolean)
    .slice(0, 2)
    .map((part) => part[0]?.toUpperCase())
    .join("");

  return (
    <Popover
      label={t("shell.userMenu")}
      width="w-72"
      button={
        <>
          <span aria-hidden="true" className="inline-flex h-8 w-8 items-center justify-center rounded-full bg-ink text-xs font-semibold text-surface">
            {initials || "·"}
          </span>
          <span className="hidden max-w-40 truncate lg:inline">{name}</span>
          <Icon name="chevronDown" size={16} className="hidden lg:block" />
        </>
      }
    >
      <div className="px-2 pb-2 pt-1">
        <p className="truncate font-semibold text-ink">{name}</p>
        {detail && <p className="truncate text-xs text-black/60">{detail}</p>}
      </div>
      <ul className="border-t border-line py-1">
        {links.map((link) => (
          <li key={link.href}>
            <Link href={link.href} className="flex min-h-11 items-center gap-3 rounded-lg px-2 text-sm hover:bg-muted">
              <Icon name={link.icon} size={18} className="text-black/60" />
              {link.label}
            </Link>
          </li>
        ))}
      </ul>
      {children && <div className="space-y-2 border-t border-line px-2 pb-1 pt-2">{children}</div>}
    </Popover>
  );
}
