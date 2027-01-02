"use client";

import { useRouter } from "next/navigation";
import { useState } from "react";

import { bookShift, cancelShift, saveTargets, type ActionResult } from "@/lib/actions";
import { useIntentKey } from "@/lib/intent-key";
import { PlusIcon } from "./icons";
import { useT } from "./i18n";
import { Notice, Sheet } from "./sheet";
import { DateField, TimeField } from "@/components/date-time-fields";

/** A local day and time in the fleet's city, as an ISO time with that city's offset. */
function cityTime(date: string, time: string, timeZone: string): string {
  const guess = new Date(`${date}T${time}:00Z`);
  const parts = new Intl.DateTimeFormat("en-GB", {
    timeZone,
    hour12: false,
    year: "numeric",
    month: "2-digit",
    day: "2-digit",
    hour: "2-digit",
    minute: "2-digit",
  })
    .formatToParts(guess)
    .reduce<Record<string, string>>((acc, p) => ({ ...acc, [p.type]: p.value }), {});
  const shown = Date.UTC(Number(parts.year), Number(parts.month) - 1, Number(parts.day), Number(parts.hour) % 24, Number(parts.minute));
  const offset = shown - guess.getTime();
  return new Date(guess.getTime() - offset).toISOString();
}

export function BookShiftButton({ date, timezone, drivers }: { date: string; timezone: string; drivers: { id: string; name: string }[] }) {
  const t = useT();
  const router = useRouter();
  const intent = useIntentKey();
  const [open, setOpen] = useState(false);
  const [result, setResult] = useState<ActionResult | null>(null);
  const [pending, setPending] = useState(false);

  return (
    <>
      <button type="button" className="btn btn-primary" onClick={() => setOpen(true)} disabled={drivers.length === 0}>
        <PlusIcon /> {t("shifts.book")}
      </button>
      <Sheet
        open={open}
        title={t("shifts.book")}
        onClose={() => {
          setOpen(false);
          setResult(null);
        }}
      >
        <form
          className="flex flex-col gap-4"
          onSubmit={async (event) => {
            event.preventDefault();
            const form = new FormData(event.currentTarget);
            const day = String(form.get("date"));
            const from = String(form.get("from"));
            const to = String(form.get("to"));
            const startsAt = cityTime(day, from, timezone);
            // A shift ending at or before it starts runs past midnight.
            const endDay = to <= from ? new Date(new Date(`${day}T12:00:00Z`).getTime() + 86_400_000).toISOString().slice(0, 10) : day;
            const endsAt = cityTime(endDay, to, timezone);
            const driver = String(form.get("driver"));
            setPending(true);
            const answer = await bookShift(driver, startsAt, endsAt, intent.key(`${driver}:${startsAt}:${endsAt}`));
            if (answer.ok) {
              intent.done();
              router.refresh();
            }
            setResult(answer);
            setPending(false);
          }}
        >
          <label className="field">
            {t("shifts.driver")}
            <select name="driver" className="input" required defaultValue="">
              <option value="" disabled>
                {t("shifts.chooseDriver")}
              </option>
              {drivers.map((d) => (
                <option key={d.id} value={d.id}>
                  {d.name}
                </option>
              ))}
            </select>
          </label>
          <label className="field">
            {t("shifts.date")}
            <DateField name="date"  className="input" required defaultValue={date} />
          </label>
          <div className="grid grid-cols-2 gap-3">
            <label className="field">
              {t("shifts.from")}
              <TimeField name="from"  className="input" required defaultValue="18:00" step={900} />
            </label>
            <label className="field">
              {t("shifts.to")}
              <TimeField name="to"  className="input" required defaultValue="22:00" step={900} />
            </label>
          </div>
          <Notice result={result} />
          <button type="submit" className="btn btn-primary" disabled={pending}>
            {pending ? t("common.saving") : t("shifts.book")}
          </button>
        </form>
      </Sheet>
    </>
  );
}

export function CancelShift({ id }: { id: string }) {
  const t = useT();
  const router = useRouter();
  const [pending, setPending] = useState(false);

  return (
    <button
      type="button"
      aria-label={t("shifts.cancelShift")}
      title={t("shifts.cancelShift")}
      disabled={pending}
      className="flex h-5 w-5 shrink-0 cursor-pointer items-center justify-center rounded border-0 bg-transparent text-ink-3 hover:bg-hover hover:text-strong"
      onClick={async () => {
        setPending(true);
        await cancelShift(id);
        router.refresh();
      }}
    >
      ✕
    </button>
  );
}

const HOURS = Array.from({ length: 24 }, (_, h) => h);

/** How many drivers the fleet wants each hour, for this day of the week (or every day). */
export function TargetsButton({ weekday, dayLabel, targets }: { weekday: number; dayLabel: string; targets: Record<string, number[]> }) {
  const t = useT();
  const router = useRouter();
  const [open, setOpen] = useState(false);
  const [result, setResult] = useState<ActionResult | null>(null);
  const [pending, setPending] = useState(false);
  const current = targets[String(weekday)] ?? Array(24).fill(0);

  return (
    <>
      <button type="button" className="btn" onClick={() => setOpen(true)}>
        {dayLabel}
      </button>
      <Sheet
        open={open}
        title={t("shifts.targetsTitle", { day: dayLabel })}
        onClose={() => {
          setOpen(false);
          setResult(null);
        }}
      >
        <form
          className="flex flex-col gap-4"
          onSubmit={async (event) => {
            event.preventDefault();
            const form = new FormData(event.currentTarget);
            const hours = HOURS.map((h) => Math.max(0, Math.min(500, Number(form.get(`h${h}`) ?? 0) || 0)));
            const days = form.get("all") === "on" ? [1, 2, 3, 4, 5, 6, 7] : [weekday];
            setPending(true);
            const answer = await saveTargets(Object.fromEntries(days.map((d) => [String(d), hours])));
            if (answer.ok) {
              setOpen(false);
              router.refresh();
            }
            setResult(answer);
            setPending(false);
          }}
        >
          <div className="grid grid-cols-6 gap-2">
            {HOURS.map((h) => (
              <label key={h} className="field gap-1 text-[11px]">
                <span className="num">{String(h).padStart(2, "0")}:00</span>
                <input name={`h${h}`} type="number" min={0} max={500} defaultValue={current[h] ?? 0} className="input num h-9 px-2 text-center" />
              </label>
            ))}
          </div>
          <label className="flex items-center gap-2 text-[13px] text-ink-2">
            <input type="checkbox" name="all" /> {t("shifts.targetsAll")}
          </label>
          <Notice result={result} />
          <button type="submit" className="btn btn-primary" disabled={pending}>
            {pending ? t("common.saving") : t("common.save")}
          </button>
        </form>
      </Sheet>
    </>
  );
}
