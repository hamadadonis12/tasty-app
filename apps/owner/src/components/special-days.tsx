"use client";

import { useState, useTransition } from "react";

import { removeSpecialDay, saveSpecialDay } from "@/lib/ops-actions";
import type { Channel, SpecialDay } from "@/lib/ops-types";
import { useIntentKey } from "@/lib/intent-key";
import { ErrorPanel } from "@/components/ui";
import { useT } from "@/components/i18n-provider";

type Slot = { opens_at: string; closes_at: string };

/**
 * Dates with other hours, or closed all day (restaurant ops, item 1): a
 * public holiday, a private event, longer hours for a match night. It
 * replaces the weekly hours for that date only.
 */
export function SpecialDays({ branchId, days, today }: { branchId: string; days: SpecialDay[]; today: string }) {
  const t = useT();
  const [pending, startTransition] = useTransition();
  const [error, setError] = useState<string | null>(null);
  const [date, setDate] = useState(today);
  const [channel, setChannel] = useState<Channel>("all");
  const [closed, setClosed] = useState(true);
  const [slots, setSlots] = useState<Slot[]>([{ opens_at: "", closes_at: "" }]);
  const [note, setNote] = useState("");
  const intent = useIntentKey();

  const ready = date !== "" && (closed || slots.every((s) => s.opens_at !== "" && s.closes_at !== ""));

  function save() {
    setError(null);
    const day = { date, channel, closed, slots, note };
    startTransition(async () => {
      const result = await saveSpecialDay(branchId, day, intent.key(JSON.stringify(day)));
      if (result.ok) {
        intent.done();
        setNote("");
      } else setError(result.message);
    });
  }

  function remove(d: SpecialDay) {
    setError(null);
    startTransition(async () => {
      const result = await removeSpecialDay(branchId, d.date, d.channel);
      if (!result.ok) setError(result.message);
    });
  }

  const input = "min-h-11 rounded-xl border border-black/15 bg-white px-3 text-sm";

  return (
    <div className="space-y-4">
      {days.length === 0 ? (
        <p className="text-sm text-black/65">{t("specialDays.none")}</p>
      ) : (
        <ul className="divide-y divide-black/10 text-sm">
          {days.map((d) => (
            <li key={d.id} className="flex flex-wrap items-center gap-3 py-2">
              <span className="font-medium tabular-nums">{d.date}</span>
              <span className="text-black/65">{t(`channelHours.${d.channel}`)}</span>
              <span>{d.closed ? t("specialDays.closedAllDay") : `${d.opens_at} – ${d.closes_at}`}</span>
              {d.note && <span className="text-black/60">{d.note}</span>}
              <button
                type="button"
                disabled={pending}
                onClick={() => remove(d)}
                className="ml-auto min-h-11 rounded-xl border border-black/15 px-3"
              >
                {t("specialDays.remove")}
              </button>
            </li>
          ))}
        </ul>
      )}

      <fieldset className="space-y-3 rounded-xl border border-black/10 p-3">
        <legend className="px-1 text-sm font-medium">{t("specialDays.add")}</legend>
        <div className="flex flex-wrap items-end gap-3">
          <label className="text-sm">
            <span className="block font-medium">{t("specialDays.date")}</span>
            <input type="date" min={today} value={date} onChange={(e) => setDate(e.target.value)} className={`mt-1 ${input}`} />
          </label>
          <label className="text-sm">
            <span className="block font-medium">{t("specialDays.for")}</span>
            <select value={channel} onChange={(e) => setChannel(e.target.value as Channel)} className={`mt-1 ${input}`}>
              <option value="all">{t("channelHours.all")}</option>
              <option value="delivery">{t("channelHours.delivery")}</option>
              <option value="pickup">{t("channelHours.pickup")}</option>
            </select>
          </label>
          <label className="flex min-h-11 items-center gap-2 text-sm">
            <input type="checkbox" checked={closed} onChange={(e) => setClosed(e.target.checked)} className="h-5 w-5" />
            {t("specialDays.closedAllDay")}
          </label>
        </div>

        {!closed && (
          <div className="space-y-2">
            {slots.map((slot, i) => (
              <div key={i} className="flex flex-wrap items-center gap-2">
                <input
                  type="time"
                  aria-label={t("specialDays.opens")}
                  value={slot.opens_at}
                  onChange={(e) => setSlots(slots.map((s, j) => (j === i ? { ...s, opens_at: e.target.value } : s)))}
                  className={input}
                />
                <span className="text-black/60">{t("hours.to")}</span>
                <input
                  type="time"
                  aria-label={t("specialDays.closes")}
                  value={slot.closes_at}
                  onChange={(e) => setSlots(slots.map((s, j) => (j === i ? { ...s, closes_at: e.target.value } : s)))}
                  className={input}
                />
                {slots.length > 1 && (
                  <button type="button" onClick={() => setSlots(slots.filter((_, j) => j !== i))} className="min-h-11 rounded-xl border border-black/15 px-3 text-sm">
                    {t("hours.removeShift")}
                  </button>
                )}
              </div>
            ))}
            <button
              type="button"
              onClick={() => setSlots([...slots, { opens_at: "", closes_at: "" }])}
              className="min-h-11 rounded-xl border border-dashed border-black/25 px-3 text-sm"
            >
              {t("hours.addShift")}
            </button>
          </div>
        )}

        <label className="block text-sm">
          <span className="block font-medium">{t("specialDays.note")}</span>
          <input value={note} maxLength={160} onChange={(e) => setNote(e.target.value)} className={`mt-1 w-full ${input}`} />
        </label>

        <button
          type="button"
          disabled={!ready || pending}
          onClick={save}
          className="min-h-11 rounded-xl bg-ink px-4 text-sm font-semibold text-white disabled:opacity-40"
        >
          {pending ? t("common.saving") : t("specialDays.save")}
        </button>
      </fieldset>

      {error && <ErrorPanel title={t("specialDays.failed")} detail={error} />}
    </div>
  );
}
