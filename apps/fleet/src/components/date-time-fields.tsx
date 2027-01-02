"use client";

import { useId, useMemo, useState, useSyncExternalStore } from "react";

/*
 * Date and time boxes that read the same on every computer.
 *
 * The browser's own <input type="date|time|datetime-local"> follows the
 * computer's region, so a laptop set to the United States showed
 * "12/03/2026" and "08:00 AM" to a Kinshasa restaurant. These boxes always
 * show the day first and the 24-hour clock, and still send the same value a
 * native box would ("2026-12-03", "08:30", "2026-12-03T08:30") under the same
 * name, so forms and server actions don't change.
 */

type Change = { target: { value: string; name?: string } };

type Common = {
  name?: string;
  id?: string;
  required?: boolean;
  disabled?: boolean;
  className?: string;
  "aria-label"?: string;
  title?: string;
  form?: string;
};

const MONTHS: Record<string, string[]> = {
  en: ["Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"],
  fr: ["janv.", "févr.", "mars", "avr.", "mai", "juin", "juil.", "août", "sept.", "oct.", "nov.", "déc."],
};

function monthNames(): string[] {
  if (typeof document === "undefined") return MONTHS.en;
  const lang = (document.documentElement.lang || "en").slice(0, 2);
  return MONTHS[lang] ?? MONTHS.en;
}

const noSubscribe = () => () => {};
const pad = (n: number) => String(n).padStart(2, "0");

// Styled in globals.css (.tl-dtf) so the three portals share one look.
const wrap = "tl-dtf";
const part = "tl-dtf-part";

function useValue(value: string | undefined, defaultValue: string | undefined) {
  const controlled = value !== undefined;
  const [own, setOwn] = useState(defaultValue ?? "");
  // A new defaultValue from the server (after a save) replaces what was shown.
  const [seen, setSeen] = useState(defaultValue);
  if (!controlled && defaultValue !== seen) {
    setSeen(defaultValue);
    setOwn(defaultValue ?? "");
  }
  return [controlled ? value ?? "" : own, setOwn, controlled] as const;
}

/* ---------- Time: "08 : 30", 24-hour clock ---------- */

export function TimeField({
  value,
  defaultValue,
  onChange,
  step = 5,
  ...rest
}: Common & { value?: string; defaultValue?: string; onChange?: (e: Change) => void; step?: number; min?: string; max?: string }) {
  const [current, setOwn, controlled] = useValue(value, defaultValue);
  const [h, m] = current ? current.slice(0, 5).split(":") : ["", ""];
  const minutes = useMemo(() => {
    const list: string[] = [];
    for (let i = 0; i < 60; i += step) list.push(pad(i));
    if (m && !list.includes(m)) {
      list.push(m);
      list.sort();
    }
    return list;
  }, [step, m]);

  const set = (hours: string, mins: string) => {
    const next = hours === "" ? "" : `${hours}:${mins === "" ? "00" : mins}`;
    if (!controlled) setOwn(next);
    onChange?.({ target: { value: next, name: rest.name } });
  };

  return (
    <span className={`${wrap} ${rest.className ?? ""}`} title={rest.title}>
      <select
        id={rest.id}
        aria-label={rest["aria-label"] ? `${rest["aria-label"]} (hour)` : "Hour"}
        value={h}
        disabled={rest.disabled}
        required={rest.required}
        onChange={(e) => set(e.target.value, m)}
        className={part}
      >
        {!rest.required && <option value="">--</option>}
        {rest.required && h === "" && <option value="" disabled>--</option>}
        {Array.from({ length: 24 }, (_, i) => pad(i)).map((x) => (
          <option key={x} value={x}>
            {x}
          </option>
        ))}
      </select>
      <span aria-hidden="true" className="tl-dtf-sep">
        :
      </span>
      <select
        aria-label={rest["aria-label"] ? `${rest["aria-label"]} (minutes)` : "Minutes"}
        value={h === "" ? "" : m || "00"}
        disabled={rest.disabled || h === ""}
        onChange={(e) => set(h, e.target.value)}
        className={part}
      >
        {h === "" && <option value="">--</option>}
        {minutes.map((x) => (
          <option key={x} value={x}>
            {x}
          </option>
        ))}
      </select>
      {rest.name && <input type="hidden" name={rest.name} value={current ? current.slice(0, 5) : ""} form={rest.form} />}
    </span>
  );
}

/* ---------- Date: "3 Dec 2026", day first ---------- */

function daysIn(year: number, month: number) {
  return new Date(Date.UTC(year, month, 0)).getUTCDate();
}

export function DateField({
  value,
  defaultValue,
  onChange,
  min,
  max,
  ...rest
}: Common & { value?: string; defaultValue?: string; onChange?: (e: Change) => void; min?: string; max?: string }) {
  const [current, setOwn, controlled] = useValue(value, defaultValue);
  const names = useSyncExternalStore(noSubscribe, monthNames, () => MONTHS.en);
  const uid = useId();

  const [y, mo, d] = current ? current.slice(0, 10).split("-") : ["", "", ""];
  const thisYear = new Date().getFullYear();
  const from = min ? Number(min.slice(0, 4)) : thisYear - 5;
  const to = max ? Number(max.slice(0, 4)) : thisYear + 5;
  const years: number[] = [];
  for (let i = from; i <= to; i++) years.push(i);
  if (y && !years.includes(Number(y))) {
    years.push(Number(y));
    years.sort((a, b) => a - b);
  }

  const set = (yy: string, mm: string, dd: string) => {
    let next = "";
    if (yy && mm && dd) {
      const day = Math.min(Number(dd), daysIn(Number(yy), Number(mm)));
      next = `${yy}-${mm}-${pad(day)}`;
    } else if (!yy && !mm && !dd) next = "";
    else {
      // Fill the missing parts from today so one change gives a whole date.
      const now = new Date();
      const yyy = yy || String(now.getFullYear());
      const mmm = mm || pad(now.getMonth() + 1);
      const ddd = dd || "01";
      next = `${yyy}-${mmm}-${pad(Math.min(Number(ddd), daysIn(Number(yyy), Number(mmm))))}`;
    }
    if (!controlled) setOwn(next);
    onChange?.({ target: { value: next, name: rest.name } });
  };

  const label = rest["aria-label"];
  return (
    <span className={`${wrap} ${rest.className ?? ""}`} title={rest.title} role="group" aria-label={label}>
      <select id={rest.id ?? uid} aria-label={label ? `${label} (day)` : "Day"} value={d} disabled={rest.disabled} required={rest.required} onChange={(e) => set(y, mo, e.target.value)} className={part}>
        <option value="">--</option>
        {Array.from({ length: y && mo ? daysIn(Number(y), Number(mo)) : 31 }, (_, i) => pad(i + 1)).map((x) => (
          <option key={x} value={x}>
            {Number(x)}
          </option>
        ))}
      </select>
      <select aria-label={label ? `${label} (month)` : "Month"} value={mo} disabled={rest.disabled} required={rest.required} onChange={(e) => set(y, e.target.value, d)} className={part}>
        <option value="">---</option>
        {names.map((n, i) => (
          <option key={n} value={pad(i + 1)}>
            {n}
          </option>
        ))}
      </select>
      <select aria-label={label ? `${label} (year)` : "Year"} value={y} disabled={rest.disabled} required={rest.required} onChange={(e) => set(e.target.value, mo, d)} className={part}>
        <option value="">----</option>
        {years.map((n) => (
          <option key={n} value={String(n)}>
            {n}
          </option>
        ))}
      </select>
      {!rest.required && current && !rest.disabled && (
        <button type="button" aria-label="Clear" onClick={() => set("", "", "")} className="tl-dtf-clear">
          ×
        </button>
      )}
      {rest.name && <input type="hidden" name={rest.name} value={current ? current.slice(0, 10) : ""} form={rest.form} />}
    </span>
  );
}

/* ---------- Date and time: "3 Dec 2026 · 08 : 30" ---------- */

export function DateTimeField({
  value,
  defaultValue,
  onChange,
  min,
  max,
  ...rest
}: Common & { value?: string; defaultValue?: string; onChange?: (e: Change) => void; min?: string; max?: string }) {
  const [current, setOwn, controlled] = useValue(value, defaultValue);
  const date = current ? current.slice(0, 10) : "";
  const time = current && current.length > 11 ? current.slice(11, 16) : "";

  const set = (nextDate: string, nextTime: string) => {
    const next = nextDate ? `${nextDate}T${nextTime || "00:00"}` : "";
    if (!controlled) setOwn(next);
    onChange?.({ target: { value: next, name: rest.name } });
  };

  const label = rest["aria-label"];
  return (
    <span className={`tl-dtf-pair ${rest.className ?? ""}`} title={rest.title}>
      <DateField id={rest.id} aria-label={label} value={date} onChange={(e) => set(e.target.value, time)} disabled={rest.disabled} required={rest.required} min={min} max={max} />
      <TimeField aria-label={label} value={time} onChange={(e) => set(date, e.target.value)} disabled={rest.disabled || !date} required={rest.required && !!date} />
      {rest.name && <input type="hidden" name={rest.name} value={current ? current.slice(0, 16) : ""} form={rest.form} />}
    </span>
  );
}
