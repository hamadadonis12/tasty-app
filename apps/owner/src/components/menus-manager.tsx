"use client";

import Link from "next/link";
import { useState, useTransition } from "react";

import {
  assignMenu,
  copyMenu,
  createMenu,
  deleteMenu,
  renameMenu,
  saveMenuServingTimes,
} from "@/lib/ops-actions";
import type { MenuSummary, MenusPayload, ServingTime } from "@/lib/ops-types";
import { useIntentKey } from "@/lib/intent-key";
import { ErrorPanel, Pill } from "@/components/ui";
import { useT } from "@/components/i18n-provider";
import { ConfirmButton } from "@/components/confirm-button";
import type { MessageKey } from "@/lib/i18n/translate";
import { TimeField } from "@/components/date-time-fields";

type Result = { ok: boolean; message: string | null };

/**
 * Create, rename, copy and remove menus; choose which branches sell each;
 * set when a whole menu is served (a breakfast menu). Sections and dishes
 * are edited on the Menu page.
 */
export function MenusManager({ branchId, data, canEdit }: { branchId: string; data: MenusPayload; canEdit: boolean }) {
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [name, setName] = useState("");
  const intent = useIntentKey();

  /*
   * `report`, when given, receives the answer instead of the panel at the
   * top: a menu's card says "Saved" or what went wrong beside the button
   * that was pressed (staging report, S12).
   */
  function run(work: () => Promise<Result>, after?: () => void, report?: (result: Result) => void) {
    setError(null);
    startTransition(async () => {
      const result = await work();
      if (result.ok) {
        intent.done();
        after?.();
      } else if (!report) setError(result.message);
      report?.(result);
    });
  }

  return (
    <div className="space-y-4">
      {error && <ErrorPanel title={t("menus.failed")} detail={error} />}

      <div className="grid items-start gap-4 md:grid-cols-2 2xl:grid-cols-4">
      {data.menus.map((menu) => (
        <MenuCard
          key={menu.id}
          branchId={branchId}
          menu={menu}
          branches={data.branches}
          canEdit={canEdit}
          pending={pending}
          run={run}
          intentKey={intent.key}
        />
      ))}
      </div>

      {data.menus.length > 0 && <TodayGlance menus={data.menus} />}

      {canEdit && (
        <form
          className="flex flex-wrap items-center gap-2"
          onSubmit={(event) => {
            event.preventDefault();
            if (name.trim() === "") return;
            run(() => createMenu(branchId, name.trim(), intent.key(`create-${name.trim()}`)), () => setName(""));
          }}
        >
          <label className="sr-only" htmlFor="new-menu">
            {t("menus.newName")}
          </label>
          <input
            id="new-menu"
            value={name}
            maxLength={120}
            placeholder={t("menus.newName")}
            onChange={(event) => setName(event.target.value)}
            className="min-h-10 min-w-0 flex-1 rounded-control border border-line-strong bg-surface px-3 text-sm"
          />
          <button
            type="submit"
            disabled={pending || name.trim() === ""}
            className="min-h-10 rounded-control bg-ink px-4 text-sm font-semibold text-surface disabled:opacity-40"
          >
            {t("menus.create")}
          </button>
        </form>
      )}
    </div>
  );
}

function MenuCard({
  branchId,
  menu,
  branches,
  canEdit,
  pending,
  run,
  intentKey,
}: {
  branchId: string;
  menu: MenuSummary;
  branches: { id: string; name: string }[];
  canEdit: boolean;
  pending: boolean;
  run: (work: () => Promise<Result>, after?: () => void, report?: (result: Result) => void) => void;
  intentKey: (what?: string) => string;
}) {
  const t = useT();
  // What the last button on this card did, said beside it.
  const [status, setStatus] = useState<{ what: "name" | "branches" | "times" | "card"; ok: boolean; text: string } | null>(null);
  const act = (what: "name" | "branches" | "times" | "card", work: () => Promise<Result>) => {
    setStatus(null);
    run(work, undefined, (result) => setStatus({ what, ok: result.ok, text: result.ok ? t("menus.saved") : (result.message ?? t("menus.failed")) }));
  };
  const said = (what: "name" | "branches" | "times" | "card") =>
    status?.what === what ? (
      <p role="status" className={`basis-full text-sm ${status.ok ? "text-emerald-800" : "text-red-800"}`}>
        {status.text}
      </p>
    ) : null;
  const [name, setName] = useState(menu.name);
  const [selected, setSelected] = useState<string[]>(menu.branch_ids);
  const [times, setTimes] = useState<ServingTime[]>(menu.serving_times);

  const branchesChanged = [...selected].sort().join() !== [...menu.branch_ids].sort().join();
  const timesChanged = JSON.stringify(times) !== JSON.stringify(menu.serving_times);
  const timesValid = times.every((w) => w.starts_at !== "" && w.ends_at !== "" && w.ends_at > w.starts_at);
  const button = "min-h-10 rounded-control border border-line-strong bg-surface px-3 text-sm font-medium disabled:opacity-40";
  const [editing, setEditing] = useState(false);
  const days = new Set(menu.serving_times.map((w) => w.weekday));
  const spans = [...new Set(menu.serving_times.map((w) => `${w.starts_at.slice(0, 5)}–${w.ends_at.slice(0, 5)}`))];

  return (
    <section aria-labelledby={`menu-${menu.id}`} className={`rounded-[1.125rem] border bg-surface p-5 ${editing ? "border-ink md:col-span-2 2xl:col-span-4" : "border-line"}`}>
      <div className="flex items-start justify-between gap-3">
        <div className="min-w-0">
          <h2 id={`menu-${menu.id}`} className="truncate text-[1rem] font-semibold text-ink">
            {menu.name}
          </h2>
          <p className="text-xs text-ink-muted">{t("menus.sections", { count: menu.section_count })}</p>
        </div>
        <span className="flex flex-wrap justify-end gap-1.5">
          {menu.sold_here ? <Pill tone="good">{t("menus.soldHere")}</Pill> : <Pill>{t("menus.notHere")}</Pill>}
          {menu.shared && <Pill tone="info">{t("menus.shared")}</Pill>}
        </span>
      </div>
      <ul className="mt-3 flex gap-1" aria-label={t("menus.servingTimes")}>
        {[0, 1, 2, 3, 4, 5, 6].map((d) => {
          const on = days.size === 0 || days.has(d);
          return (
            <li
              key={d}
              aria-label={`${t(`weekday.${d}` as MessageKey)}: ${on ? t("menus.served") : t("menus.notServed")}`}
              className={`inline-flex h-7 min-w-8 flex-1 items-center justify-center rounded-md text-[0.7rem] font-semibold ${on ? "bg-ink text-surface" : "bg-muted text-ink-subtle"}`}
            >
              {t(`weekday.${d}` as MessageKey).slice(0, 2)}
            </li>
          );
        })}
      </ul>
      <p className="tl-num mt-2.5 text-sm font-semibold text-ink">{spans.length === 0 ? t("menus.servedWhenOpen") : spans.join(", ")}</p>
      <div className="mt-3 flex flex-wrap items-center gap-2">
        <button type="button" onClick={() => setEditing(!editing)} aria-expanded={editing} className="min-h-9 rounded-control border border-line-strong px-3.5 text-sm font-semibold text-ink hover:bg-muted">
          {editing ? t("menus.close") : t("menus.edit")}
        </button>
        <Link href={`/menu?menu=${menu.id}`} className="text-sm font-medium text-brand-text hover:underline">
          {t("menus.editDishes")}
        </Link>
      </div>

      {editing && (
      <div className="mt-5 space-y-4 border-t border-line pt-4 text-sm">
        <p className="text-ink-muted">
          {t("menus.sections", { count: menu.section_count })} ·{" "}
          <Link href={`/menu?menu=${menu.id}`} className="font-medium underline">
            {t("menus.editDishes")}
          </Link>
        </p>

        {canEdit && (
          <div className="flex flex-wrap items-center gap-2">
            <label className="sr-only" htmlFor={`name-${menu.id}`}>
              {t("menus.rename")}
            </label>
            <input
              id={`name-${menu.id}`}
              value={name}
              maxLength={120}
              onChange={(event) => setName(event.target.value)}
              className="min-h-11 min-w-0 flex-1 rounded-control border border-line-strong bg-surface px-3"
            />
            <button
              type="button"
              disabled={pending || name.trim() === "" || name.trim() === menu.name}
              onClick={() => act("name", () => renameMenu(branchId, menu.id, name.trim()))}
              className={button}
            >
              {t("menus.rename")}
            </button>
            {said("name")}
          </div>
        )}

        <fieldset className="space-y-2">
          <legend className="font-medium">{t("menus.soldAt")}</legend>
          <div className="flex flex-wrap gap-4">
            {branches.map((b) => (
              <label key={b.id} className="flex min-h-11 items-center gap-2">
                <input
                  type="checkbox"
                  disabled={!canEdit}
                  checked={selected.includes(b.id)}
                  onChange={() =>
                    setSelected((current) => (current.includes(b.id) ? current.filter((id) => id !== b.id) : [...current, b.id]))
                  }
                  className="h-5 w-5"
                />
                {b.name}
              </label>
            ))}
          </div>
          {canEdit && (
            <button
              type="button"
              disabled={pending || !branchesChanged}
              onClick={() => act("branches", () => assignMenu(branchId, menu.id, selected))}
              className={button}
            >
              {t("menus.saveBranches")}
            </button>
          )}
          {said("branches")}
        </fieldset>

        <fieldset className="space-y-2">
          <legend className="font-medium">{t("menus.servingTimes")}</legend>
          {times.length === 0 && <p className="text-ink-muted">{t("menus.servedWhenOpen")}</p>}
          {times.map((w, i) => (
            <div key={i} className="flex flex-wrap items-center gap-2">
              <select
                aria-label={t("menus.day")}
                disabled={!canEdit}
                value={w.weekday}
                onChange={(e) => setTimes(times.map((x, j) => (j === i ? { ...x, weekday: Number(e.target.value) } : x)))}
                className="min-h-11 rounded-control border border-line-strong bg-surface px-3"
              >
                {[0, 1, 2, 3, 4, 5, 6].map((d) => (
                  <option key={d} value={d}>
                    {t(`weekday.${d}` as MessageKey)}
                  </option>
                ))}
              </select>
              <TimeField
                aria-label={t("menus.from")}
                disabled={!canEdit}
                value={w.starts_at}
                onChange={(e) => setTimes(times.map((x, j) => (j === i ? { ...x, starts_at: e.target.value } : x)))}
                className="min-h-11 rounded-control border border-line-strong bg-surface px-3"
              />
              <span className="text-ink-subtle">{t("hours.to")}</span>
              <TimeField
                aria-label={t("menus.until")}
                disabled={!canEdit}
                value={w.ends_at}
                onChange={(e) => setTimes(times.map((x, j) => (j === i ? { ...x, ends_at: e.target.value } : x)))}
                className="min-h-11 rounded-control border border-line-strong bg-surface px-3"
              />
              {canEdit && (
                <button type="button" onClick={() => setTimes(times.filter((_, j) => j !== i))} className={button}>
                  {t("hours.removeShift")}
                </button>
              )}
            </div>
          ))}
          {canEdit && (
            <div className="flex flex-wrap gap-2">
              <button
                type="button"
                onClick={() => setTimes([...times, { weekday: 0, starts_at: "", ends_at: "" }])}
                className="min-h-10 rounded-control border border-dashed border-line-strong px-3"
              >
                {t("menus.addTime")}
              </button>
              <button
                type="button"
                disabled={pending || !timesChanged || !timesValid}
                onClick={() => act("times", () => saveMenuServingTimes(branchId, menu.id, times))}
                className={button}
              >
                {t("menus.saveTimes")}
              </button>
            </div>
          )}
          {canEdit && timesChanged && !timesValid && <p className="text-sm text-red-800">{t("menus.timesInvalid")}</p>}
          {said("times")}
        </fieldset>

        {canEdit && (
          <div className="flex flex-wrap gap-2 border-t border-line pt-3">
            <button
              type="button"
              disabled={pending}
              onClick={() => act("card", () => copyMenu(branchId, menu.id, false, intentKey(`copy-${menu.id}`)))}
              className={button}
            >
              {t("menus.copy")}
            </button>
            {menu.sold_here && menu.shared && (
              <button
                type="button"
                disabled={pending}
                onClick={() => act("card", () => copyMenu(branchId, menu.id, true, intentKey(`own-${menu.id}`)))}
                className={button}
              >
                {t("menus.ownCopy")}
              </button>
            )}
            {/* Asked on the page, as removing a dish is (S12). */}
            <ConfirmButton
              label={t("menus.delete")}
              confirmLabel={t("menus.confirmDeleteYes", { name: menu.name })}
              disabled={pending}
              onConfirm={() => act("card", () => deleteMenu(branchId, menu.id))}
              className="min-h-10 rounded-control border border-red-300 bg-surface px-3 text-sm font-medium text-danger disabled:opacity-40"
            />
            {said("card")}
          </div>
        )}
      </div>
      )}
    </section>
  );
}

/** Today's menus on one line from 06:00 to 02:00: which is served when. */
function TodayGlance({ menus }: { menus: MenuSummary[] }) {
  const t = useT();
  const weekday = (new Date().getDay() + 6) % 7;
  const start = 6 * 60;
  const length = 20 * 60;
  const minutes = (hhmm: string) => {
    const [h, m] = hhmm.split(":").map(Number);
    const value = (h ?? 0) * 60 + (m ?? 0);
    return value < start ? value + 24 * 60 : value;
  };
  const rows = menus
    .map((menu) => {
      const today = menu.serving_times.filter((w) => w.weekday === weekday);
      const windows = menu.serving_times.length === 0 ? [{ from: start, to: start + length }] : today.map((w) => ({ from: minutes(w.starts_at), to: Math.max(minutes(w.ends_at), minutes(w.starts_at) + 15) }));
      return { menu, windows };
    })
    .filter((row) => row.windows.length > 0);

  return (
    <section aria-labelledby="today-glance" className="rounded-[1.125rem] border border-line bg-surface p-5">
      <h2 id="today-glance" className="text-[1rem] font-semibold text-ink">
        {t("menus.todayGlance", { day: t(`weekday.${weekday}` as MessageKey) })}
      </h2>
      {rows.length === 0 ? (
        <p className="mt-3 text-sm text-ink-muted">{t("menus.noneToday")}</p>
      ) : (
        <div className="mt-4 space-y-2">
          {rows.map(({ menu, windows }, i) => (
            <div key={menu.id} className="relative h-7">
              {windows.map((w, j) => (
                <span
                  key={j}
                  className={`absolute top-0 flex h-7 items-center truncate rounded-md px-2 text-xs font-semibold ${i % 2 === 0 ? "bg-ink text-surface" : "bg-brand text-on-primary"}`}
                  style={{ left: `${Math.max(0, ((w.from - start) / length) * 100)}%`, width: `${Math.max(4, ((Math.min(w.to, start + length) - Math.max(w.from, start)) / length) * 100)}%` }}
                >
                  {menu.name}
                </span>
              ))}
            </div>
          ))}
          <div className="flex justify-between pt-2 text-xs text-ink-subtle">
            {["06:00", "10:00", "14:00", "18:00", "22:00", "02:00"].map((h) => (
              <span key={h} className="tl-num">
                {h}
              </span>
            ))}
          </div>
        </div>
      )}
    </section>
  );
}
