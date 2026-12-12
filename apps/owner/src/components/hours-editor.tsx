"use client";

import { useMemo, useState, useTransition } from "react";

import { saveHours } from "@/lib/actions";
import { saveChannelHours } from "@/lib/ops-actions";
import type { Channel } from "@/lib/ops-types";
import { ErrorPanel } from "@/components/ui";
import { WEEKDAYS, type OpeningHour } from "@/lib/types";
import { findProblems, newKey, toPayload, toShifts, type Shift } from "@/lib/hours";
import { useIntentKey } from "@/lib/intent-key";
import { useT } from "@/components/i18n-provider";
import type { MessageKey } from "@/lib/i18n/translate";

/**
 * The week, behind one Save.
 *
 * Opening hours decide whether customers can order at all, so they are staged
 * rather than applied per keystroke - half an edit would close the branch in
 * the middle of service.
 *
 * A day can have several shifts (lunch and dinner); every shift the API holds
 * is shown and kept. Day 0 is Monday, the same numbering as the API.
 */
export function HoursEditor({
  branchId,
  hours,
  channel = "all",
}: {
  branchId: string;
  hours: OpeningHour[];
  /** Which week: all orders, or delivery or pickup only (restaurant ops, item 1). */
  channel?: Channel;
}) {
  const [shifts, setShifts] = useState<Shift[]>(() => toShifts(hours));

  const t = useT();
  const dayName = (weekday: number) => t(`weekday.${weekday}` as MessageKey);
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [saved, setSaved] = useState(false);
  const intent = useIntentKey();

  const original = useMemo(() => JSON.stringify(toPayload(toShifts(hours))), [hours]);
  const dirty = JSON.stringify(toPayload(shifts)) !== original;
  const problems = findProblems(shifts);

  function change(key: string, field: "opens_at" | "closes_at", value: string) {
    intent.done();
    setShifts((current) => current.map((s) => (s.key === key ? { ...s, [field]: value } : s)));
    setSaved(false);
  }

  function add(weekday: number) {
    intent.done();
    setShifts((current) => [...current, { weekday, opens_at: "", closes_at: "", key: newKey() }]);
    setSaved(false);
  }

  function remove(key: string) {
    intent.done();
    setShifts((current) => current.filter((s) => s.key !== key));
    setSaved(false);
  }

  function save() {
    setError(null);
    setSaved(false);

    startTransition(async () => {
      const key = intent.key(JSON.stringify([channel, toPayload(shifts)]));
      const result =
        channel === "all"
          ? await saveHours(branchId, toPayload(shifts), key)
          : await saveChannelHours(branchId, channel, toPayload(shifts), key);

      if (result.ok) {
        setSaved(true);
        intent.done();
      }
      else setError(result.message);
    });
  }

  const inputClass = "min-h-11 rounded-xl border border-black/15 bg-white px-3 text-sm";

  return (
    <div data-unsaved={dirty ? "true" : "false"} className="space-y-3">
      <ul className="space-y-3">
        {WEEKDAYS.map((_, weekday) => {
          const day = shifts.filter((s) => s.weekday === weekday);

          return (
            <li key={weekday} className="flex flex-wrap items-start gap-2">
              <span className="w-24 pt-3 text-sm">{dayName(weekday)}</span>
              <div className="flex flex-col gap-2">
                {day.length === 0 && <span className="pt-3 text-xs text-black/60">{t("hours.closed")}</span>}
                {day.map((shift) => (
                  <div key={shift.key} className="flex flex-wrap items-center gap-2">
                    <input
                      type="time"
                      aria-label={t("hours.opensAt", { day: dayName(weekday) })}
                      value={shift.opens_at}
                      onChange={(event) => change(shift.key, "opens_at", event.target.value)}
                      className={inputClass}
                    />
                    <span className="text-black/60">{t("hours.to")}</span>
                    <input
                      type="time"
                      aria-label={t("hours.closesAt", { day: dayName(weekday) })}
                      value={shift.closes_at}
                      onChange={(event) => change(shift.key, "closes_at", event.target.value)}
                      className={inputClass}
                    />
                    <button
                      type="button"
                      onClick={() => remove(shift.key)}
                      className="min-h-11 rounded-xl border border-black/15 px-3 text-sm"
                    >
                      {t("hours.removeShift")}
                    </button>
                  </div>
                ))}
                <button
                  type="button"
                  onClick={() => add(weekday)}
                  className="min-h-11 self-start rounded-xl border border-dashed border-black/25 px-3 text-sm"
                >
                  {t("hours.addShift")}
                </button>
              </div>
            </li>
          );
        })}
      </ul>

      {problems.length > 0 && (
        <ul role="alert" className="space-y-1 text-sm text-red-800">
          {problems.map((p) => (
            <li key={`${p.weekday}-${p.problem}`}>
              {t("hours.invalid", { day: dayName(p.weekday), problem: t(`hours.problem.${p.problem}` as MessageKey) })}
            </li>
          ))}
        </ul>
      )}

      <div className="flex items-center gap-3">
        <button
          type="button"
          disabled={!dirty || pending || problems.length > 0}
          onClick={save}
          className="min-h-11 rounded-xl bg-primary px-4 text-sm font-semibold text-on-primary disabled:opacity-40"
        >
          {pending ? t("common.saving") : t("hours.save")}
        </button>
        {saved && (
          <span role="status" className="text-sm text-emerald-800">
            {t("hours.saved")}
          </span>
        )}
      </div>

      {error && <ErrorPanel title={t("hours.saveFailed")} detail={error} />}
    </div>
  );
}
