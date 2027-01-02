"use client";

import { useState, useTransition } from "react";

import { removeSpecialDay, saveSpecialDay } from "@/lib/ops-actions";
import type { Channel, SpecialDay } from "@/lib/ops-types";
import { useIntentKey } from "@/lib/intent-key";
import { ErrorPanel } from "@/components/ui";
import { useLocale, useT } from "@/components/i18n-provider";
import { intlTag } from "@/lib/format";
import { DateField, TimeField } from "@/components/date-time-fields";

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
  const [adding, setAdding] = useState(false);
  const locale = useLocale();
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
        setAdding(false);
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

  const input = "min-h-11 rounded-xl border border-line-strong bg-surface px-3 text-sm";
  const dayLabel = (date: string) =>
    new Date(`${date}T12:00:00Z`).toLocaleDateString(intlTag(locale), { day: "numeric", month: "short", weekday: "short", timeZone: "UTC" });

  return (
    <div className="space-y-4">
      {days.length === 0 ? (
        <p className="text-sm text-ink-muted">{t("specialDays.none")}</p>
      ) : (
        <ul className="divide-y divide-line text-sm">
          {days.map((d) => (
            <li key={d.id} className="flex flex-wrap items-center gap-3 py-2.5">
              <span className="min-w-0 flex-1">
                <span className="font-extrabold tabular-nums text-ink">{dayLabel(d.date)}</span>
                {d.note && <span className="text-ink"> · {d.note}</span>}
                {d.channel !== "all" && <span className="block text-xs text-ink-muted">{t(`channelHours.${d.channel}`)}</span>}
              </span>
              <span className={d.closed ? "font-bold text-danger" : "tabular-nums text-ink"}>
                {d.closed ? t("specialDays.closed") : `${d.opens_at} – ${d.closes_at}`}
              </span>
              <button
                type="button"
                disabled={pending}
                onClick={() => remove(d)}
                aria-label={t("specialDays.removeDay", { date: dayLabel(d.date) })}
                className="inline-flex h-9 w-9 items-center justify-center rounded-control text-ink-muted hover:bg-muted hover:text-danger"
              >
                <span aria-hidden="true">×</span>
              </button>
            </li>
          ))}
        </ul>
      )}

      {!adding ? (
        <button
          type="button"
          onClick={() => setAdding(true)}
          className="inline-flex min-h-10 items-center rounded-control border border-dashed border-line-strong px-4 text-sm font-bold text-ink-muted hover:bg-muted hover:text-ink"
        >
          {t("specialDays.addButton")}
        </button>
      ) : (
      <fieldset className="space-y-3 rounded-xl border border-line p-3">
        <legend className="px-1 text-sm font-medium">{t("specialDays.add")}</legend>
        <div className="flex flex-wrap items-end gap-3">
          <label className="text-sm">
            <span className="block font-medium">{t("specialDays.date")}</span>
            <DateField  min={today} value={date} onChange={(e) => setDate(e.target.value)} className={`mt-1 ${input}`} />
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
                <TimeField
                  aria-label={t("specialDays.opens")}
                  value={slot.opens_at}
                  onChange={(e) => setSlots(slots.map((s, j) => (j === i ? { ...s, opens_at: e.target.value } : s)))}
                  className={input}
                />
                <span className="text-ink-muted">{t("hours.to")}</span>
                <TimeField
                  aria-label={t("specialDays.closes")}
                  value={slot.closes_at}
                  onChange={(e) => setSlots(slots.map((s, j) => (j === i ? { ...s, closes_at: e.target.value } : s)))}
                  className={input}
                />
                {slots.length > 1 && (
                  <button type="button" onClick={() => setSlots(slots.filter((_, j) => j !== i))} className="min-h-11 rounded-xl border border-line-strong px-3 text-sm">
                    {t("hours.removeShift")}
                  </button>
                )}
              </div>
            ))}
            <button
              type="button"
              onClick={() => setSlots([...slots, { opens_at: "", closes_at: "" }])}
              className="min-h-11 rounded-xl border border-dashed border-line-strong px-3 text-sm"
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
          className="min-h-11 rounded-xl bg-primary px-4 text-sm font-semibold text-on-primary disabled:opacity-40"
        >
          {pending ? t("common.saving") : t("specialDays.save")}
        </button>
      </fieldset>
      )}

      {error && <ErrorPanel title={t("specialDays.failed")} detail={error} />}
    </div>
  );
}
