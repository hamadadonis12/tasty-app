"use client";

import { useEffect, useId, useState } from "react";

export type TabItem = {
  id: string;
  label: string;
  /** A small number beside the label, e.g. documents waiting. */
  count?: number;
  content: React.ReactNode;
};

/**
 * Tabs for a record page (admin design close-out).
 *
 * Every panel is already on the page (the server loaded the record once);
 * the tabs only choose which one shows. The open tab is kept in the address
 * (#documents), so a link or a reload opens the same tab. Arrow keys move
 * between tabs, as people expect of tabs.
 */
export function Tabs({ items, label }: { items: TabItem[]; label: string }) {
  const base = useId();
  const [current, setCurrent] = useState(items[0]?.id ?? "");

  useEffect(() => {
    const fromHash = () => {
      const wanted = window.location.hash.replace(/^#/, "");
      if (items.some((item) => item.id === wanted)) setCurrent(wanted);
    };
    fromHash();
    window.addEventListener("hashchange", fromHash);
    return () => window.removeEventListener("hashchange", fromHash);
    // The list of tabs does not change while the page is open.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, []);

  const choose = (id: string, focus = false) => {
    setCurrent(id);
    window.history.replaceState(null, "", `#${id}`);
    if (focus) document.getElementById(`${base}-tab-${id}`)?.focus();
  };

  const onKey = (event: React.KeyboardEvent, index: number) => {
    const step = event.key === "ArrowRight" ? 1 : event.key === "ArrowLeft" ? -1 : 0;
    if (step === 0) return;
    event.preventDefault();
    const next = items[(index + step + items.length) % items.length];
    if (next) choose(next.id, true);
  };

  return (
    <div>
      <div role="tablist" aria-label={label} className="flex gap-1 overflow-x-auto border-b border-line">
        {items.map((item, index) => {
          const selected = item.id === current;
          return (
            <button
              key={item.id}
              id={`${base}-tab-${item.id}`}
              type="button"
              role="tab"
              aria-selected={selected}
              aria-controls={`${base}-panel-${item.id}`}
              tabIndex={selected ? 0 : -1}
              onClick={() => choose(item.id)}
              onKeyDown={(event) => onKey(event, index)}
              className={`-mb-px inline-flex min-h-11 shrink-0 items-center gap-2 border-b-2 px-3 text-sm font-medium transition-colors ${
                selected ? "border-brand text-ink" : "border-transparent text-black/60 hover:border-line-strong hover:text-ink"
              }`}
            >
              {item.label}
              {item.count !== undefined && (
                <span className={`rounded-full px-1.5 text-xs tabular-nums ${selected ? "bg-brand-soft text-brand-text" : "bg-muted text-black/60"}`}>
                  {item.count}
                </span>
              )}
            </button>
          );
        })}
      </div>
      {items.map((item) => (
        <div
          key={item.id}
          id={`${base}-panel-${item.id}`}
          role="tabpanel"
          aria-labelledby={`${base}-tab-${item.id}`}
          hidden={item.id !== current}
          className="space-y-6 pt-6"
        >
          {item.content}
        </div>
      ))}
    </div>
  );
}
