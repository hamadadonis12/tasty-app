"use client";

import { useRouter } from "next/navigation";
import { useState } from "react";

import { bookShift, cancelShift, copyLastWeek, decideRequest, type ActionResult } from "@/lib/actions";
import { clock, dayName, shortDate } from "@/lib/format";
import { useIntentKey } from "@/lib/intent-key";
import type { ShiftRequest, ShiftWeek, WeekShift } from "@/lib/types";
import { useLocale, useT } from "./i18n";
import { Avatar, Pill } from "./kit";
import { Notice, Sheet } from "./sheet";

/** A local day and time in the company's city, as an ISO time with that city's offset. */
export function cityTime(date: string, time: string, timeZone: string): string {
  const guess = new Date(`${date}T${time}:00Z`);
  const parts = new Intl.DateTimeFormat("en-GB", { timeZone, hour12: false, year: "numeric", month: "2-digit", day: "2-digit", hour: "2-digit", minute: "2-digit" })
    .formatToParts(guess)
    .reduce<Record<string, string>>((acc, p) => ({ ...acc, [p.type]: p.value }), {});
  const shown = Date.UTC(Number(parts.year), Number(parts.month) - 1, Number(parts.day), Number(parts.hour) % 24, Number(parts.minute));
  return new Date(guess.getTime() - (shown - guess.getTime())).toISOString();
}

function addDays(date: string, days: number): string {
  const d = new Date(`${date}T12:00:00Z`);
  d.setUTCDate(d.getUTCDate() + days);
  return d.toISOString().slice(0, 10);
}

export const SLOT_HOURS: Record<string, [string, string]> = { lunch: ["11:00", "15:00"], dinner: ["18:00", "23:00"], late: ["23:00", "02:00"] };

type Driver = { id: string; name: string };

/** "Copy last week": the week before's shifts, booked again seven days on. */
export function CopyWeekButton({ start, disabled }: { start: string; disabled: boolean }) {
  const t = useT();
  const router = useRouter();
  const intent = useIntentKey();
  const [result, setResult] = useState<ActionResult | null>(null);
  const [pending, setPending] = useState(false);

  return (
    <div className="flex flex-col items-end gap-1">
      <button
        type="button"
        className="btn-quiet h40"
        disabled={disabled || pending}
        title={disabled ? t("shifts.nothingToCopy") : undefined}
        onClick={async () => {
          setPending(true);
          const answer = await copyLastWeek(start, intent.key(start));
          if (answer.ok) intent.done();
          setResult(answer);
          setPending(false);
          router.refresh();
        }}
      >
        {pending ? t("common.saving") : t("shifts.copyLastWeek")}
      </button>
      {result && (
        <div className="max-w-[320px]">
          <Notice result={result} />
        </div>
      )}
    </div>
  );
}

/**
 * "Add a shift" of the approved design: the day and the slot, then the
 * drivers who work it, each shown as free, already working that week, or
 * having asked for the day off. Can repeat on the same day for three more weeks.
 */
export function AddShiftButton({ week, drivers, timezone, preset }: { week: ShiftWeek; drivers: Driver[]; timezone: string; preset?: { date: string; slot: string } }) {
  const t = useT();
  const locale = useLocale();
  const router = useRouter();
  const intent = useIntentKey();
  const firstFuture = week.days.find((d) => d.slots.some((s) => !s.over))?.date ?? week.days[0]?.date ?? "";
  const [open, setOpen] = useState(false);
  const [date, setDate] = useState(preset?.date ?? firstFuture);
  const [slot, setSlot] = useState(preset?.slot ?? "dinner");
  const [chosen, setChosen] = useState<string[]>([]);
  const [repeat, setRepeat] = useState(false);
  const [result, setResult] = useState<ActionResult | null>(null);
  const [pending, setPending] = useState(false);

  const day = week.days.find((d) => d.date === date);
  const slotInfo = day?.slots.find((s) => s.slot === slot);
  const dayOff = new Set(week.requests.filter((r) => r.kind === "day_off" && r.day === date).map((r) => r.driver.id));
  const shiftsOf = (id: string) => week.people.find((p) => p.driver_id === id)?.shifts.length ?? 0;
  const busy = (id: string) => {
    const person = week.people.find((p) => p.driver_id === id);
    if (!person || !slotInfo) return false;
    return person.shifts.some((s) => s.starts_at < slotInfo.ends_at && s.ends_at > slotInfo.starts_at);
  };
  const covered = slotInfo ? slotInfo.planned + chosen.length >= slotInfo.asked && slotInfo.asked > 0 : false;

  return (
    <>
      <button type="button" className="btn-ink" onClick={() => setOpen(true)} disabled={drivers.length === 0}>
        {t("shifts.addShift")}
      </button>
      <Sheet
        open={open}
        title={t("shifts.addTitle")}
        intro={t("shifts.addIntro")}
        onClose={() => {
          setOpen(false);
          setResult(null);
          setChosen([]);
        }}
      >
        <form
          className="flex flex-col gap-3"
          onSubmit={async (event) => {
            event.preventDefault();
            if (chosen.length === 0) return;
            const [from, to] = SLOT_HOURS[slot] ?? ["18:00", "23:00"];
            setPending(true);
            let last: ActionResult = { ok: true, message: null };
            let booked = 0;
            for (const weekOffset of repeat ? [0, 1, 2, 3] : [0]) {
              const d = addDays(date, weekOffset * 7);
              const startsAt = cityTime(d, from, timezone);
              const endsAt = cityTime(to <= from ? addDays(d, 1) : d, to, timezone);
              for (const driver of chosen) {
                const answer = await bookShift(driver, startsAt, endsAt, intent.key(`${driver}:${startsAt}`));
                if (answer.ok) booked++;
                else last = answer;
              }
            }
            intent.done();
            setPending(false);
            setResult(last.ok ? { ok: true, message: t("shifts.bookedCount", { count: booked }) } : { ok: booked > 0, message: `${t("shifts.bookedCount", { count: booked })} ${last.message ?? ""}` });
            router.refresh();
            if (last.ok) setChosen([]);
          }}
        >
          <div className="grid grid-cols-2 gap-3">
            <label className="field">
              {t("shifts.day")}
              <select className="input" value={date} onChange={(e) => setDate(e.target.value)}>
                {week.days.map((d) => (
                  <option key={d.date} value={d.date}>
                    {dayName(d.date, locale)} {shortDate(`${d.date}T12:00:00Z`, locale, timezone)}
                  </option>
                ))}
              </select>
            </label>
            <label className="field">
              {t("shifts.slot")}
              <select className="input" value={slot} onChange={(e) => setSlot(e.target.value)}>
                {(["lunch", "dinner", "late"] as const).map((s) => (
                  <option key={s} value={s}>
                    {t(`shifts.slot.${s}`)}
                  </option>
                ))}
              </select>
            </label>
          </div>
          <div className="text-[12px] font-bold text-[var(--kit-muted)]">
            {slotInfo && slotInfo.asked > 0 ? t("shifts.askedFor", { asked: slotInfo.asked, planned: slotInfo.planned }) : t("shifts.drivers")}
          </div>
          <div className="flex max-h-[260px] flex-col gap-1.5 overflow-y-auto">
            {drivers.map((d) => {
              const checked = chosen.includes(d.id);
              const already = busy(d.id);
              const off = dayOff.has(d.id);
              return (
                <label key={d.id} className={`flex cursor-pointer items-center gap-3 rounded-[12px] border px-3 py-2 ${checked ? "border-[var(--strong)]" : "border-[var(--kit-field-line)]"} ${already ? "opacity-50" : ""}`}>
                  <Avatar name={d.name} size={28} />
                  <span className="min-w-0 flex-1 truncate text-[13px] font-bold">{d.name}</span>
                  <span className="text-[12px] text-[var(--kit-muted)]">
                    {already ? t("shifts.alreadyOn") : off ? t("shifts.askedDayOff") : shiftsOf(d.id) > 0 ? t("shifts.shiftsThisWeek", { count: shiftsOf(d.id) }) : t("shifts.freeThatDay")}
                  </span>
                  <input
                    type="checkbox"
                    checked={checked}
                    disabled={already}
                    onChange={() => setChosen(checked ? chosen.filter((x) => x !== d.id) : [...chosen, d.id])}
                    className="h-4 w-4 accent-[#141414]"
                  />
                </label>
              );
            })}
          </div>
          <label className="flex items-center gap-2 text-[13px]">
            <input type="checkbox" checked={repeat} onChange={(e) => setRepeat(e.target.checked)} className="h-4 w-4 accent-[#FF9930]" />
            {t("shifts.repeat")}
          </label>
          {slotInfo && slotInfo.asked > 0 && chosen.length > 0 && (
            <p className={`m-0 rounded-[12px] px-3 py-2 text-[13px] font-semibold ${covered ? "bg-[var(--pill-green-bg)] text-[var(--pill-green)]" : "bg-[var(--pill-amber-bg)] text-[var(--pill-amber)]"}`}>
              {covered ? t("shifts.willCover") : t("shifts.stillShort", { count: slotInfo.asked - slotInfo.planned - chosen.length })}
            </p>
          )}
          <Notice result={result} />
          <div className="flex gap-2">
            <button type="button" className="btn-quiet h40" onClick={() => setOpen(false)}>
              {t("common.cancel")}
            </button>
            <span className="flex-1" />
            <button type="submit" className="btn-ink" disabled={pending || chosen.length === 0}>
              {pending ? t("common.saving") : chosen.length === 0 ? t("shifts.addShift") : t("shifts.addFor", { count: chosen.length })}
            </button>
          </div>
        </form>
      </Sheet>
    </>
  );
}

/** "Edit" beside a driver in "Who works this week": their shifts, each one can be cancelled. */
export function PersonShifts({ name, shifts, timezone }: { name: string; shifts: WeekShift[]; timezone: string }) {
  const t = useT();
  const locale = useLocale();
  const router = useRouter();
  const [open, setOpen] = useState(false);
  const [result, setResult] = useState<ActionResult | null>(null);

  return (
    <>
      <button type="button" className="btn-quiet" onClick={() => setOpen(true)}>
        {t("shifts.edit")}
      </button>
      <Sheet open={open} title={t("shifts.shiftsOf", { name })} onClose={() => setOpen(false)}>
        <ul className="m-0 flex list-none flex-col p-0">
          {shifts.map((s) => (
            <li key={s.id} className="kv">
              <span className="num">
                {shortDate(s.starts_at, locale, timezone)} {clock(s.starts_at, timezone)}–{clock(s.ends_at, timezone)}
                {s.checked_in_at && <span className="ml-2">{s.late_check_in ? <Pill tone="amber">{t("shifts.lateCheckIn", { time: clock(s.checked_in_at, timezone) })}</Pill> : <Pill tone="green">{t("shifts.checkedIn", { time: clock(s.checked_in_at, timezone) })}</Pill>}</span>}
              </span>
              <span>
                {s.cancellable && (
                  <button
                    type="button"
                    className="btn-quiet"
                    onClick={async () => {
                      const answer = await cancelShift(s.id);
                      setResult(answer.ok ? { ok: true, message: t("shifts.cancelled") } : answer);
                      router.refresh();
                    }}
                  >
                    {t("shifts.cancel")}
                  </button>
                )}
              </span>
            </li>
          ))}
        </ul>
        <Notice result={result} />
      </Sheet>
    </>
  );
}

/** Drivers' requests to swap a shift or take a day off; approve (giving the shift to someone) or decline. */
export function RequestsPanel({ requests, drivers, timezone }: { requests: ShiftRequest[]; drivers: Driver[]; timezone: string }) {
  const t = useT();
  const locale = useLocale();
  const [results, setResults] = useState<Record<string, ActionResult>>({});
  const [giveTo, setGiveTo] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState<string | null>(null);
  const router = useRouter();

  if (requests.length === 0) return <p className="m-0 text-[13px] text-[var(--kit-muted)]">{t("requests.none")}</p>;

  return (
    <ul className="m-0 flex list-none flex-col p-0">
      {requests.map((r) => (
        <li key={r.id} className="flex flex-col gap-2 border-t border-[var(--kit-row)] py-3 first:border-t-0">
          <div className="flex items-center gap-2.5">
            <Avatar name={r.driver.name} size={30} />
            <div className="min-w-0 flex-1">
              <div className="text-[13px] font-bold text-[var(--strong)]">{r.driver.name}</div>
              <div className="num text-[12px] text-[var(--kit-muted)]">
                {r.kind === "swap" && r.shift
                  ? t("requests.swapLine", { when: `${shortDate(r.shift.starts_at, locale, timezone)} ${clock(r.shift.starts_at, timezone)}–${clock(r.shift.ends_at, timezone)}` })
                  : t("requests.dayOffLine", { day: r.day ? shortDate(`${r.day}T12:00:00Z`, locale, timezone) : "" })}
              </div>
            </div>
            <Pill tone="amber">{t(r.kind === "swap" ? "requests.swap" : "requests.dayOff")}</Pill>
          </div>
          {r.note && <p className="m-0 rounded-[10px] bg-[var(--kit-seg)] px-3 py-2 text-[12px]">“{r.note}”</p>}
          <div className="flex flex-wrap items-center gap-2">
            {r.kind === "swap" && (
              <select className="input h-9 max-w-[200px] text-[12px]" value={giveTo[r.id] ?? ""} onChange={(e) => setGiveTo({ ...giveTo, [r.id]: e.target.value })} aria-label={t("requests.giveTo")}>
                <option value="">{t("requests.giveToNobody")}</option>
                {drivers
                  .filter((d) => d.id !== r.driver.id)
                  .map((d) => (
                    <option key={d.id} value={d.id}>
                      {d.name}
                    </option>
                  ))}
              </select>
            )}
            <span className="flex-1" />
            <button
              type="button"
              className="btn-quiet"
              disabled={busy === r.id}
              onClick={async () => {
                setBusy(r.id);
                const answer = await decideRequest(r.id, false, "", null);
                setResults({ ...results, [r.id]: answer });
                setBusy(null);
                router.refresh();
              }}
            >
              {t("requests.decline")}
            </button>
            <button
              type="button"
              className="btn-ink !h-9"
              disabled={busy === r.id}
              onClick={async () => {
                setBusy(r.id);
                const answer = await decideRequest(r.id, true, "", giveTo[r.id] || null);
                setResults({ ...results, [r.id]: answer });
                setBusy(null);
                router.refresh();
              }}
            >
              {t("requests.approve")}
            </button>
          </div>
          {results[r.id] && <Notice result={results[r.id]} />}
        </li>
      ))}
    </ul>
  );
}
