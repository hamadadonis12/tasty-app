"use client";

import { useActionState, useState } from "react";

import { useT } from "@/components/i18n-provider";
import { saveHomeRows, type SettingsResult } from "@/lib/app-settings-actions";
import type { MessageKey } from "@/lib/i18n/messages";

type Row = { key: string; on: boolean };

/**
 * The customer app's Home rows, in order (admin design 2027, Marketing):
 * move a row up or down, switch it off, see the Home beside it, then save.
 * The restaurant list always comes last in the app and is not here.
 */
export function HomeRowsEditor({ initial }: { initial: Row[] }) {
  const t = useT();
  const [rows, setRows] = useState<Row[]>(initial);
  const [state, save, saving] = useActionState<SettingsResult | null, FormData>(saveHomeRows, null);
  const changed = JSON.stringify(rows) !== JSON.stringify(initial);

  const move = (index: number, by: -1 | 1) =>
    setRows((now) => {
      const next = [...now];
      const [row] = next.splice(index, 1);
      next.splice(index + by, 0, row);
      return next;
    });
  const label = (key: string) => t(`homeRows.row.${key}` as MessageKey);
  const hint = (key: string) => t(`homeRows.hint.${key}` as MessageKey);

  return (
    <div className="grid gap-5 xl:grid-cols-[minmax(0,1fr)_17rem] [&>*]:min-w-0">
      <form action={save} className="space-y-3">
        <input type="hidden" name="home_rows" value={JSON.stringify(rows)} />
        <ol className="space-y-2">
          {rows.map((row, i) => (
            <li key={row.key} className={`flex items-center gap-3 rounded-xl border border-line px-3 py-2.5 ${row.on ? "bg-surface" : "bg-muted/60"}`}>
              <div className="flex flex-col">
                <button type="button" onClick={() => move(i, -1)} disabled={i === 0} aria-label={t("homeRows.up", { row: label(row.key) })} className="rounded px-1 leading-none text-black/60 hover:text-ink disabled:opacity-30">
                  ▲
                </button>
                <button type="button" onClick={() => move(i, 1)} disabled={i === rows.length - 1} aria-label={t("homeRows.down", { row: label(row.key) })} className="rounded px-1 leading-none text-black/60 hover:text-ink disabled:opacity-30">
                  ▼
                </button>
              </div>
              <span className="min-w-0 flex-1">
                <span className={`block text-sm font-semibold ${row.on ? "text-ink" : "text-black/55"}`}>{label(row.key)}</span>
                <span className="block text-xs text-black/60">{hint(row.key)}</span>
              </span>
              <button
                type="button"
                role="switch"
                aria-checked={row.on}
                aria-label={label(row.key)}
                onClick={() => setRows((now) => now.map((r) => (r.key === row.key ? { ...r, on: !r.on } : r)))}
                className={`relative h-6 w-11 shrink-0 rounded-full transition-colors ${row.on ? "bg-success" : "bg-line-strong"}`}
              >
                <span className={`absolute top-0.5 h-5 w-5 rounded-full bg-white shadow transition-[left] ${row.on ? "left-[1.375rem]" : "left-0.5"}`} />
              </button>
            </li>
          ))}
        </ol>
        <div className="flex flex-wrap items-center gap-3">
          <button type="submit" disabled={saving || !changed} className="rounded-lg bg-primary px-4 py-2 text-sm font-semibold text-on-primary disabled:opacity-50">
            {saving ? t("common.saving") : t("common.save")}
          </button>
          {changed && (
            <button type="button" onClick={() => setRows(initial)} className="text-sm font-medium text-black/60 underline">
              {t("homeRows.undo")}
            </button>
          )}
          {state && (
            <p role="status" className={`text-sm ${state.ok ? "text-success" : "text-danger"}`}>
              {state.message}
            </p>
          )}
        </div>
      </form>

      <aside aria-label={t("homeRows.preview")} className="space-y-2">
        <h3 className="text-sm font-semibold text-ink">{t("homeRows.preview")}</h3>
        <div className="mx-auto w-full max-w-[15rem] rounded-[2rem] border-[6px] border-[#0e0f11] bg-[var(--kit-field)] p-3 text-[#1c1b1b]">
          <div className="mb-2 h-6 rounded-full bg-[var(--k-neutral-bg)]" />
          {rows
            .filter((r) => r.on)
            .map((r) => (
              <div key={r.key} className="mb-2">
                <p className="mb-1 text-[10px] font-semibold">{label(r.key)}</p>
                {r.key === "banners" ? (
                  <div className="h-14 rounded-lg bg-gradient-to-br from-[#5b2c0a] to-[#ff9930]" />
                ) : r.key === "cuisines" ? (
                  <div className="flex gap-1.5">
                    {["#ffcf9e", "#c8e6c2", "#ffb3a7", "#ffe08a"].map((c) => (
                      <span key={c} className="h-7 w-7 rounded-full" style={{ background: c }} />
                    ))}
                  </div>
                ) : r.key === "recent_searches" ? (
                  <div className="flex gap-1">
                    <span className="h-4 w-12 rounded-full bg-[var(--k-neutral-bg)]" />
                    <span className="h-4 w-10 rounded-full bg-[var(--k-neutral-bg)]" />
                  </div>
                ) : (
                  <div className="flex gap-1.5">
                    <span className="h-10 flex-1 rounded-lg bg-[#f3e7da]" />
                    <span className="h-10 flex-1 rounded-lg bg-[#e3ecdf]" />
                  </div>
                )}
              </div>
            ))}
          <p className="mt-1 text-[10px] font-semibold">{t("homeRows.allRestaurants")}</p>
          <div className="mt-1 h-8 rounded-lg bg-[#eee]" />
        </div>
      </aside>
    </div>
  );
}
