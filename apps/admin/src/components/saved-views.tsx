"use client";

import Link from "next/link";
import { useState, useSyncExternalStore } from "react";

import { useT } from "@/components/i18n-provider";
import { Popover } from "@/components/menus";

type View = { name: string; query: string };
const KEY = "tastylife.admin.savedViews.orders";
const listeners = new Set<() => void>();

function read(): string {
  try {
    return window.localStorage.getItem(KEY) ?? "[]";
  } catch {
    return "[]";
  }
}

function write(views: View[]) {
  try {
    window.localStorage.setItem(KEY, JSON.stringify(views.slice(0, 12)));
  } catch {
    // Private browsing: nothing is kept.
  }
  listeners.forEach((l) => l());
}

function parse(raw: string): View[] {
  try {
    const list = JSON.parse(raw) as unknown;
    return Array.isArray(list) ? list.filter((v): v is View => typeof v?.name === "string" && typeof v?.query === "string") : [];
  } catch {
    return [];
  }
}

/**
 * "Saved views": the orders list's filters kept under a name, on this
 * computer only (a convenience, not shared with colleagues).
 */
export function SavedViews({ path, query }: { path: string; query: string }) {
  const t = useT();
  const raw = useSyncExternalStore(
    (l) => {
      listeners.add(l);
      return () => listeners.delete(l);
    },
    read,
    () => "[]",
  );
  const views = parse(raw);
  const [name, setName] = useState("");

  return (
    <Popover label={t("orders.savedViews")} width="w-72" buttonClassName="tl-btn-quiet !h-10 !rounded-xl" button={<>{t("orders.savedViews")} <span aria-hidden="true">▾</span></>}>
      {(close) => (
        <div className="space-y-2 p-1">
          {views.length === 0 ? (
            <p className="m-0 px-1 text-[13px] text-ink-muted">{t("orders.noSavedViews")}</p>
          ) : (
            <ul className="m-0 list-none p-0">
              {views.map((v) => (
                <li key={v.name} className="flex items-center gap-1">
                  <Link href={`${path}${v.query ? `?${v.query}` : ""}`} onClick={close} className="min-h-9 flex-1 truncate rounded-[10px] px-2 py-2 text-[13px] font-semibold hover:bg-muted">
                    {v.name}
                  </Link>
                  <button
                    type="button"
                    aria-label={t("orders.removeView", { name: v.name })}
                    onClick={() => write(views.filter((x) => x.name !== v.name))}
                    className="h-8 w-8 rounded-lg text-ink-muted hover:bg-muted"
                  >
                    ×
                  </button>
                </li>
              ))}
            </ul>
          )}
          <form
            className="flex gap-1.5 border-t border-line pt-2"
            onSubmit={(event) => {
              event.preventDefault();
              const clean = name.trim().slice(0, 40);
              if (!clean) return;
              write([{ name: clean, query }, ...views.filter((v) => v.name !== clean)]);
              setName("");
            }}
          >
            <label className="sr-only" htmlFor="saved-view-name">
              {t("orders.viewName")}
            </label>
            <input
              id="saved-view-name"
              value={name}
              onChange={(e) => setName(e.target.value)}
              placeholder={t("orders.viewName")}
              className="h-9 min-w-0 flex-1 rounded-[10px] border px-2 text-[13px]"
            />
            <button type="submit" className="h-9 rounded-[10px] bg-primary px-3 text-[13px] font-bold text-on-primary">
              {t("orders.saveView")}
            </button>
          </form>
        </div>
      )}
    </Popover>
  );
}
