import type { Metadata } from "next";
import Link from "next/link";

import { BookShiftButton, CancelShift, TargetsButton } from "@/components/shift-tools";
import { ChevronLeft, ChevronRight } from "@/components/icons";
import { api } from "@/lib/api";
import { hourLabel, shortRuns, weekday } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import { currentFleet } from "@/lib/session";
import type { DriverList, ShiftBoard } from "@/lib/types";

export const metadata: Metadata = { title: "Shifts" };

function addDays(date: string, days: number): string {
  const d = new Date(`${date}T12:00:00Z`);
  d.setUTCDate(d.getUTCDate() + days);
  return d.toISOString().slice(0, 10);
}

/** The day's shifts: drivers needed against booked, hour by hour, and who works when. */
export default async function ShiftsPage({ searchParams }: { searchParams: Promise<{ date?: string }> }) {
  const params = await searchParams;
  const me = await currentFleet();
  const t = await getT();
  const locale = await getLocale();
  const date = params.date && /^\d{4}-\d{2}-\d{2}$/.test(params.date) ? params.date : null;

  const [board, drivers] = await Promise.all([api<ShiftBoard>(`/fleet/shifts${date ? `?date=${date}` : ""}`), api<DriverList>("/fleet/drivers")]);

  const used = board.hours.filter((h) => h.needed > 0 || h.booked > 0).map((h) => h.hour);
  const firstShift = Math.min(...board.rows.flatMap((r) => r.shifts.map((s) => Math.floor(s.from))), 24);
  const start = Math.max(0, Math.min(6, used[0] ?? 6, firstShift));
  const end = 24;
  const span = end - start;
  const hours = board.hours.filter((h) => h.hour >= start && h.hour < end);
  const peak = Math.max(1, ...hours.map((h) => Math.max(h.needed, h.booked)));
  // The banner names the worst stretch: the hours missing the most drivers.
  const most = Math.max(0, ...board.hours.map((h) => h.short));
  const worst =
    most === 0
      ? undefined
      : shortRuns(board.hours.map((h) => ({ hour: h.hour, short: h.short >= Math.ceil(most * 0.75) ? h.short : 0 }))).sort(
          (a, b) => b.count - a.count || b.to - b.from - (a.to - a.from),
        )[0];
  const hasTargets = board.hours.some((h) => h.needed > 0);
  const pct = (hour: number) => `${((Math.min(end, Math.max(start, hour)) - start) / span) * 100}%`;
  const weekdayIso = ((new Date(`${board.date}T12:00:00Z`).getUTCDay() + 6) % 7) + 1;

  return (
    <div className="page flex flex-col gap-6">
      <header className="flex flex-wrap items-center gap-4">
        <h1 className="display m-0 text-[30px] text-strong">{t("shifts.title")}</h1>
        <div className="flex items-center gap-1.5">
          <Link href={`/shifts?date=${addDays(board.date, -1)}`} className="btn btn-sm" aria-label={t("shifts.prev")}>
            <ChevronLeft />
          </Link>
          <Link href="/shifts" className="btn btn-sm">
            {t("common.today")}
          </Link>
          <Link href={`/shifts?date=${addDays(board.date, 1)}`} className="btn btn-sm" aria-label={t("shifts.next")}>
            <ChevronRight />
          </Link>
          <span className="ml-2 text-[15px] text-ink-2 first-letter:uppercase">{weekday(board.date, locale)}</span>
        </div>
        <div className="ml-auto flex gap-2">
          <TargetsButton weekday={weekdayIso} dayLabel={weekday(board.date, locale)} targets={board.targets} />
          <BookShiftButton
            date={board.date}
            timezone={board.timezone}
            drivers={drivers.drivers.filter((d) => d.status !== "not_approved").map((d) => ({ id: d.driver_id, name: d.name ?? "" }))}
          />
        </div>
      </header>

      <p className="m-0 text-[13px] text-ink-3">{me.fleet.require_shift ? t("shifts.required") : t("shifts.notRequired")}</p>

      <section className="card p-6" aria-labelledby="needed-title">
        <div className="mb-5 flex flex-wrap items-center gap-4">
          <h2 id="needed-title" className="display m-0 text-[17px] text-strong">
            {t("shifts.neededTitle")}
          </h2>
          <span className="flex items-center gap-4 text-xs text-ink-2">
            <span className="flex items-center gap-1.5">
              <span className="h-2.5 w-2.5 rounded-sm border border-dashed border-[var(--ink-3)]" /> {t("shifts.needed")}
            </span>
            <span className="flex items-center gap-1.5">
              <span className="h-2.5 w-2.5 rounded-sm bg-mint" /> {t("shifts.booked")}
            </span>
          </span>
          <span className="ml-auto">
            {!hasTargets ? (
              <span className="text-[13px] text-ink-3">{t("shifts.noTargets")}</span>
            ) : worst ? (
              <span className="badge badge-tomato text-[13px]">
                {t("shifts.short", { count: worst.count, from: hourLabel(worst.from), to: hourLabel(worst.to) })}
              </span>
            ) : (
              <span className="badge badge-mint text-[13px]">{t("shifts.covered")}</span>
            )}
          </span>
        </div>
        <div className="flex h-[150px] items-end gap-1.5" role="img" aria-label={hours.map((h) => `${hourLabel(h.hour)}: ${h.booked}/${h.needed}`).join(", ")}>
          {hours.map((h) => (
            <div key={h.hour} className="flex flex-1 flex-col items-center gap-1.5">
              <div className="relative flex h-[120px] w-full items-end justify-center">
                {h.needed > 0 && (
                  <span
                    className="absolute bottom-0 w-full rounded-md border border-dashed"
                    style={{
                      height: `${(h.needed / peak) * 100}%`,
                      borderColor: h.short > 0 ? "rgba(242,84,91,.75)" : "var(--line-strong)",
                      background: h.short > 0 ? "rgba(242,84,91,.06)" : undefined,
                    }}
                  />
                )}
                <span
                  className="relative w-[62%] rounded-md"
                  style={{ height: `${Math.max(h.booked > 0 ? 4 : 0, (h.booked / peak) * 100)}%`, background: "var(--mint)" }}
                />
              </div>
              <span className="num text-[10px] text-ink-3">{String(h.hour).padStart(2, "0")}</span>
            </div>
          ))}
        </div>
      </section>

      <section className="card p-6" aria-labelledby="timeline-title">
        <h2 id="timeline-title" className="display m-0 mb-4 text-[17px] text-strong">
          {t("shifts.timeline")}
        </h2>
        {board.rows.length === 0 ? (
          <p className="m-0 text-[13px] text-ink-3">{t("shifts.empty")}</p>
        ) : (
          <div className="overflow-x-auto">
            <div className="relative min-w-[760px]">
              <div className="num ml-[180px] flex border-b border-line pb-2 text-[11px] text-ink-3">
                {Array.from({ length: span / 2 }, (_, i) => start + i * 2).map((h) => (
                  <span key={h} className="flex-1">
                    {hourLabel(h)}
                  </span>
                ))}
              </div>
              <div className="relative">
                {board.now_hour !== null && board.now_hour >= start && (
                  <div
                    className="pointer-events-none absolute top-0 bottom-0 z-0"
                    style={{ left: `calc(180px + (100% - 180px) * ${(board.now_hour - start) / span})` }}
                  >
                    <div className="h-full w-px bg-[color-mix(in_oklab,var(--saffron)_55%,transparent)]" />
                    <span className="num absolute -top-0.5 left-1.5 text-[10px] text-saffron">{t("shifts.now")}</span>
                  </div>
                )}
                {board.rows.map((row) => (
                  <div key={row.driver_id} className="flex items-center border-b border-[var(--line-soft)] py-2.5">
                    <div className="w-[180px] shrink-0 truncate pr-3 text-[14px] font-medium">{row.name}</div>
                    <div className="relative h-8 flex-1">
                      {row.shifts.map((s) => (
                        <div
                          key={s.id}
                          className="num absolute top-0 z-10 flex h-8 items-center justify-between gap-1 overflow-hidden rounded-lg border border-[var(--line-strong)] bg-[var(--shift)] px-2.5 text-[12px] text-ink"
                          style={{ left: pct(s.from), width: `calc(${pct(s.to)} - ${pct(s.from)})` }}
                        >
                          <span className="truncate">
                            {hourLabel(s.from)}–{hourLabel(s.to)}
                          </span>
                          {s.cancellable && <CancelShift id={s.id} />}
                        </div>
                      ))}
                    </div>
                  </div>
                ))}
              </div>
            </div>
          </div>
        )}
      </section>
    </div>
  );
}
