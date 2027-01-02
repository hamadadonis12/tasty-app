"use client";

import { useMemo, useRef, useState, useTransition } from "react";

import { useT } from "./i18n-provider";
import { ErrorPanel } from "./ui";
import { uploadItemPhoto } from "@/lib/actions";
import { useIntentKey } from "@/lib/intent-key";
import { applyToSelected, editsBetween, type TableRow } from "@/lib/menu-table";
import { resizePhoto } from "@/lib/photo-resize";
import { importMenu, saveMenuTable } from "@/lib/portal-actions";
import type { Availability, BulkResult } from "@/lib/portal-types";
import type { MessageKey } from "@/lib/i18n/translate";

const AVAILABILITY: Availability[] = ["available", "out_of_stock_until_open", "hidden"];
const CELL = "min-h-9 w-full rounded-md border border-transparent bg-transparent px-2 text-sm hover:border-line-strong focus:border-brand focus:bg-surface focus:outline-none";

/**
 * The menu as one table (restaurant portal, "Menu table"): prices,
 * availability and categories for many dishes at once, a bar to change the
 * selected dishes together, and dish photos. Saving always asks the API to
 * check every row first and shows what would change; nothing is saved while
 * a row has a problem. Staff (no menu permission) change availability only.
 */
export function MenuTable({
  branchId,
  rows: initial,
  categories,
  canEditMenu,
}: {
  branchId: string;
  rows: TableRow[];
  categories: { id: string; name: string }[];
  canEditMenu: boolean;
}) {
  const t = useT();
  const [rows, setRows] = useState(initial);
  const [baseline, setBaseline] = useState(initial);
  const [selected, setSelected] = useState<Set<string>>(new Set());
  const [filter, setFilter] = useState("");
  const [check, setCheck] = useState<BulkResult | null>(null);
  const [message, setMessage] = useState<{ ok: boolean; text: string | null } | null>(null);
  const [pending, startTransition] = useTransition();
  const intent = useIntentKey();

  const edits = useMemo(() => editsBetween(baseline, rows), [baseline, rows]);
  const changed = new Set(edits.map((e) => e.id));
  const problems = new Map((check?.rows ?? []).filter((r) => r.errors.length > 0 && r.id).map((r) => [r.id as string, r.errors]));
  const visible = rows.filter((row) => row.name.toLowerCase().includes(filter.trim().toLowerCase()));

  const update = (id: string, change: Partial<TableRow>) => {
    setCheck(null);
    setRows((current) => current.map((row) => (row.id === id ? { ...row, ...change } : row)));
  };

  function send(dryRun: boolean) {
    setMessage(null);
    startTransition(async () => {
      const answer = await saveMenuTable(branchId, edits, dryRun, intent.key(JSON.stringify([dryRun, edits])));
      setCheck(answer.result ?? null);
      if (!answer.ok) {
        setMessage({ ok: false, text: answer.message });
      } else if (!dryRun) {
        intent.done();
        setBaseline(rows);
        setCheck(null);
        setMessage({ ok: true, text: t("menuTable.saved", { count: answer.result?.saved ?? 0 }) });
      }
    });
  }

  const bulk = (change: Parameters<typeof applyToSelected>[2]) => {
    setCheck(null);
    setRows((current) => applyToSelected(current, selected, change));
  };

  return (
    <div className="space-y-3">
      <div className="flex flex-wrap items-end gap-2">
        <label className="text-sm">
          <span className="block text-ink-muted">{t("menuTable.search")}</span>
          <input value={filter} onChange={(e) => setFilter(e.target.value)} className="min-h-10 min-w-56 rounded-control border border-line-strong bg-surface px-3 text-sm" />
        </label>
        {selected.size > 0 && (
          <div className="flex flex-wrap items-end gap-2 rounded-xl bg-ink p-2 text-sm text-surface [&_select]:border-surface/30 [&_select]:bg-ink [&_input]:border-surface/30" role="group" aria-label={t("menuTable.selectedBar")}>
            <span className="self-center font-medium">{t("menuTable.selected", { count: selected.size })}</span>
            <select aria-label={t("menuTable.setAvailability")} defaultValue="" onChange={(e) => e.target.value && bulk({ availability: e.target.value as Availability })} className={CELL + " w-auto"}>
              <option value="">{t("menuTable.setAvailability")}</option>
              {AVAILABILITY.map((a) => (
                <option key={a} value={a}>
                  {t(`menuTable.availability.${a}` as MessageKey)}
                </option>
              ))}
            </select>
            {canEditMenu && (
              <>
                <select aria-label={t("menuTable.moveTo")} defaultValue="" onChange={(e) => e.target.value && bulk({ categoryId: e.target.value })} className={CELL + " w-auto"}>
                  <option value="">{t("menuTable.moveTo")}</option>
                  {categories.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                    </option>
                  ))}
                </select>
                <form
                  className="flex items-end gap-1"
                  onSubmit={(e) => {
                    e.preventDefault();
                    const value = Number(new FormData(e.currentTarget).get("percent"));
                    if (Number.isFinite(value) && value !== 0 && value > -100 && value <= 500) bulk({ pricePercent: value });
                  }}
                >
                  <input name="percent" type="number" step="1" aria-label={t("menuTable.pricePercent")} placeholder="+10 %" className={CELL + " w-24"} />
                  <button type="submit" className="min-h-10 rounded-lg border border-surface/30 px-2">
                    {t("menuTable.applyPercent")}
                  </button>
                </form>
              </>
            )}
            <button type="button" onClick={() => setSelected(new Set())} className="min-h-10 px-2 underline">
              {t("menuTable.clearSelection")}
            </button>
          </div>
        )}
      </div>

      <div className="overflow-x-auto rounded-panel border bg-surface">
        <table className="w-full min-w-[44rem] text-sm">
          <thead>
            <tr className="border-b border-line bg-muted text-left text-xs font-medium text-ink-muted">
              <th className="w-10 p-2.5">
                <input
                  type="checkbox"
                  aria-label={t("menuTable.selectAll")}
                  checked={visible.length > 0 && visible.every((r) => selected.has(r.id))}
                  onChange={(e) => setSelected(e.target.checked ? new Set(visible.map((r) => r.id)) : new Set())}
                  className="h-4 w-4"
                />
              </th>
              <th className="p-2">{t("menuTable.photo")}</th>
              <th className="p-2">{t("menuTable.dish")}</th>
              <th className="p-2">{t("menuTable.category")}</th>
              <th className="p-2">{t("menuTable.price")}</th>
              <th className="p-2">{t("menuTable.availability")}</th>
            </tr>
          </thead>
          <tbody>
            {visible.map((row) => (
              <tr key={row.id} className={`border-t border-line align-middle ${changed.has(row.id) ? "bg-brand-soft" : "hover:bg-muted/50"}`}>
                <td className="p-2">
                  <input
                    type="checkbox"
                    aria-label={t("menuTable.select", { dish: row.name })}
                    checked={selected.has(row.id)}
                    onChange={(e) => {
                      const next = new Set(selected);
                      if (e.target.checked) next.add(row.id);
                      else next.delete(row.id);
                      setSelected(next);
                    }}
                    className="h-4 w-4"
                  />
                </td>
                <td className="p-2">
                  <PhotoCell branchId={branchId} row={row} canEdit={canEditMenu} onUploaded={(url) => update(row.id, { imageUrl: url })} />
                </td>
                <td className="p-2">
                  <p className="font-semibold text-ink">{row.name}</p>
                  {problems.get(row.id)?.map((error) => (
                    <p key={error} className="text-xs text-red-800">
                      {error}
                    </p>
                  ))}
                </td>
                <td className="p-2">
                  <select
                    aria-label={t("menuTable.categoryOf", { dish: row.name })}
                    value={row.categoryId}
                    disabled={!canEditMenu}
                    onChange={(e) => update(row.id, { categoryId: e.target.value })}
                    className={CELL}
                  >
                    {categories.map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.name}
                      </option>
                    ))}
                  </select>
                </td>
                <td className="p-2">
                  <span className="inline-flex items-center gap-1.5 whitespace-nowrap">
                    <input
                      aria-label={t("menuTable.priceOf", { dish: row.name })}
                      inputMode="decimal"
                      value={row.price}
                      disabled={!canEditMenu}
                      onChange={(e) => update(row.id, { price: e.target.value })}
                      className={`${CELL} w-28 text-right tabular-nums`}
                    />
                    <span aria-hidden="true" className="text-xs font-bold text-ink-muted">FC</span>
                  </span>
                </td>
                <td className="p-2">
                  <select
                    aria-label={t("menuTable.availabilityOf", { dish: row.name })}
                    value={row.availability}
                    onChange={(e) => update(row.id, { availability: e.target.value as Availability })}
                    className={CELL}
                  >
                    {AVAILABILITY.map((a) => (
                      <option key={a} value={a}>
                        {t(`menuTable.availability.${a}` as MessageKey)}
                      </option>
                    ))}
                  </select>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>

      <div
        className={`sticky bottom-20 z-10 flex flex-wrap items-center gap-2 rounded-[1.125rem] border px-4 py-3 md:bottom-4 ${
          edits.length > 0 ? "border-brand/40 bg-brand-soft shadow-lg" : "border-line bg-surface"
        }`}
      >
        <span className={`mr-auto text-sm ${edits.length > 0 ? "font-semibold text-brand-text" : "text-ink-muted"}`}>
          {edits.length > 0 ? t("menuTable.notSaved", { count: edits.length }) : t("menuTable.changes", { count: 0 })}
        </span>
        <button type="button" disabled={pending || edits.length === 0} onClick={() => { setRows(baseline); setCheck(null); }} className="min-h-10 rounded-control px-3 text-sm font-medium text-ink-muted hover:bg-surface disabled:opacity-50">
          {t("menuTable.undo")}
        </button>
        <button type="button" disabled={pending || edits.length === 0} onClick={() => send(true)} className="min-h-10 rounded-control border border-line-strong bg-surface px-4 text-sm font-semibold disabled:opacity-50">
          {t("menuTable.check")}
        </button>
        <button type="button" disabled={pending || edits.length === 0} onClick={() => send(false)} className="min-h-10 rounded-control bg-ink px-4 text-sm font-semibold text-surface disabled:opacity-50">
          {pending ? t("common.saving") : t("menuTable.saveAll")}
        </button>
      </div>

      {check && <CheckSummary result={check} />}
      {message && !message.ok && <ErrorPanel title={t("menuTable.saveFailed")} detail={message.text ?? undefined} />}
      {message?.ok && (
        <p role="status" className="text-sm text-emerald-800">
          {message.text}
        </p>
      )}
    </div>
  );
}

/** The API's check, in words: how many dishes change, are added, or have a problem. */
export function CheckSummary({ result, showRows = false }: { result: BulkResult; showRows?: boolean }) {
  const t = useT();
  const s = result.summary;

  return (
    <div role="status" className={`rounded-xl border p-3 text-sm ${result.valid ? "border-emerald-200 bg-emerald-50" : "border-red-200 bg-red-50"}`}>
      <p className="font-semibold">{result.valid ? t("menuTable.checkOk") : t("menuTable.checkProblems", { count: s.problems })}</p>
      <p>{t("menuTable.checkCounts", { update: s.update, create: s.create, unchanged: s.unchanged })}</p>
      {showRows && (
        <table className="mt-2 w-full text-xs">
          <thead>
            <tr className="text-left text-black/65">
              <th className="py-1">{t("menuTable.row")}</th>
              <th className="py-1">{t("menuTable.dish")}</th>
              <th className="py-1">{t("menuTable.what")}</th>
            </tr>
          </thead>
          <tbody>
            {result.rows
              .filter((r) => r.action !== "unchanged")
              .map((r) => (
                <tr key={r.row} className="border-t border-black/10 align-top">
                  <td className="py-1 tabular-nums">{r.row}</td>
                  <td className="py-1">{r.name}</td>
                  <td className="py-1">
                    {r.errors.length > 0 ? (
                      <span className="text-red-800">{r.errors.join(" ")}</span>
                    ) : (
                      <>
                        <span className="font-medium">{t(`menuTable.action.${r.action}` as MessageKey)}</span>
                        {Object.entries(r.changes).map(([field, [before, after]]) => (
                          <span key={field} className="block text-black/70">
                            {t(`menuTable.field.${field}` as MessageKey)}: {before === null || before === undefined ? "—" : String(before)} → {String(after ?? "—")}
                          </span>
                        ))}
                      </>
                    )}
                  </td>
                </tr>
              ))}
          </tbody>
        </table>
      )}
    </div>
  );
}

/** A dish's photo: made smaller in the browser, then sent; the server makes its thumbnail and medium copies. */
function PhotoCell({ branchId, row, canEdit, onUploaded }: { branchId: string; row: TableRow; canEdit: boolean; onUploaded: (url: string) => void }) {
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const input = useRef<HTMLInputElement>(null);

  return (
    <div className="w-24">
      {row.imageUrl ? (
        // eslint-disable-next-line @next/next/no-img-element -- served from the storage disk, any host
        <img src={row.imageUrl} alt={t("menu.photoAlt", { item: row.name })} className="h-12 w-12 rounded-lg object-cover" />
      ) : (
        <span className="block h-12 w-12 rounded-lg bg-muted" aria-hidden="true" />
      )}
      {canEdit && (
        <label className="mt-1 block cursor-pointer whitespace-nowrap text-xs font-semibold text-primary hover:underline">
          {pending ? t("common.saving") : row.imageUrl ? t("menu.changePhoto") : t("menu.addPhoto")}
          <input
            ref={input}
            type="file"
            accept="image/jpeg,image/png,image/webp"
            aria-label={t("menu.photoOf", { item: row.name })}
            className="sr-only"
            disabled={pending}
            onChange={(event) => {
              const file = event.target.files?.[0];
              if (!file) return;
              setError(null);
              startTransition(async () => {
                const smaller = await resizePhoto(file);
                const form = new FormData();
                form.append("image", smaller, smaller.name);
                const answer = await uploadItemPhoto(branchId, row.id, form);
                if (answer.ok) onUploaded(URL.createObjectURL(smaller));
                else setError(answer.message);
                if (input.current) input.current.value = "";
              });
            }}
          />
        </label>
      )}
      {error && <p className="mt-1 text-xs text-red-800">{error}</p>}
    </div>
  );
}

/**
 * The menu as a spreadsheet: download it, change it in Excel or Google
 * Sheets, and bring it back. The file is checked row by row first and
 * shown; only then can it be imported, all or nothing.
 */
export function MenuImport({ branchId }: { branchId: string }) {
  const t = useT();
  const form = useRef<HTMLFormElement>(null);
  const [check, setCheck] = useState<BulkResult | null>(null);
  const [message, setMessage] = useState<{ ok: boolean; text: string | null } | null>(null);
  const [pending, startTransition] = useTransition();
  const intent = useIntentKey();

  function run(dryRun: boolean) {
    if (!form.current) return;
    const data = new FormData(form.current);
    setMessage(null);
    startTransition(async () => {
      const answer = await importMenu(branchId, data, dryRun, intent.key(`import-${dryRun}`));
      setCheck(answer.result ?? null);
      if (!answer.ok) setMessage({ ok: false, text: answer.message });
      else if (!dryRun) {
        intent.done();
        setCheck(null);
        form.current?.reset();
        setMessage({ ok: true, text: t("menuTable.imported", { count: answer.result?.saved ?? 0 }) });
      }
    });
  }

  return (
    <div className="space-y-3 text-sm">
      <div className="flex flex-wrap items-center gap-2">
        <a href={`/downloads/menu?branch=${branchId}`} className="min-h-11 rounded-xl border border-black/15 bg-white px-4 py-2.5 font-semibold">
          {t("menuTable.download")}
        </a>
        <form ref={form} onSubmit={(e) => { e.preventDefault(); run(true); }} className="flex flex-wrap items-center gap-2">
          <input
            type="file"
            name="file"
            accept=".csv,text/csv"
            aria-label={t("menuTable.file")}
            onChange={() => setCheck(null)}
            className="text-sm file:min-h-11 file:rounded-xl file:border file:border-black/15 file:bg-white file:px-3"
          />
          <button type="submit" disabled={pending} className="min-h-11 rounded-xl border border-black/15 bg-white px-4 font-semibold disabled:opacity-60">
            {pending ? t("common.working") : t("menuTable.checkFile")}
          </button>
        </form>
      </div>
      <p className="text-xs text-black/65">{t("menuTable.importHint")}</p>
      {check && <CheckSummary result={check} showRows />}
      {check?.valid && check.dry_run && (
        <button type="button" disabled={pending} onClick={() => run(false)} className="min-h-11 rounded-xl bg-ink px-4 font-semibold text-white disabled:opacity-60">
          {t("menuTable.import", { count: check.summary.update + check.summary.create })}
        </button>
      )}
      {message && !message.ok && <ErrorPanel title={t("menuTable.importFailed")} detail={message.text ?? undefined} />}
      {message?.ok && <p role="status" className="text-emerald-800">{message.text}</p>}
    </div>
  );
}
