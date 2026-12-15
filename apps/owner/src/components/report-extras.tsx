import type { Translator } from "@/lib/i18n/translate";
import type { MessageKey } from "@/lib/i18n/translate";
import type { Headline } from "@/lib/portal-types";

/**
 * The sales report's extra views (restaurant portal, "Sales reports"),
 * drawn as plain HTML on the server like charts.tsx: no chart library.
 */

/** How much a figure moved since the period before, in plain words: "+12 %", "−3 %", "new", or nothing. */
export function change(now: number, before: number): { text: string; tone: "up" | "down" | "flat" } | null {
  if (before === 0 && now === 0) return null;
  if (before === 0) return { text: "new", tone: "up" };
  const percent = Math.round(((now - before) / before) * 100);
  if (percent === 0) return { text: "0 %", tone: "flat" };
  return { text: `${percent > 0 ? "+" : "−"}${Math.abs(percent)} %`, tone: percent > 0 ? "up" : "down" };
}

/**
 * This period beside the period before it: orders, revenue, average basket,
 * cancellations, stars. For cancellations, going up is bad, so its colours
 * are the other way round.
 */
export function CompareStats({
  current,
  previous,
  money,
  t,
}: {
  current: Headline;
  previous: Headline;
  money: (centimes: number) => string;
  t: Translator;
}) {
  const rows: { label: MessageKey; now: number; before: number; show: (v: number) => string; worseWhenUp?: boolean }[] = [
    { label: "reports.delivered", now: current.orders_delivered, before: previous.orders_delivered, show: String },
    { label: "reports.revenue", now: current.revenue_centimes, before: previous.revenue_centimes, show: money },
    { label: "reports.averageBasket", now: current.average_order_centimes, before: previous.average_order_centimes, show: money },
    { label: "reports.cancelled", now: current.orders_cancelled, before: previous.orders_cancelled, show: String, worseWhenUp: true },
    {
      label: "reports.averageStars",
      now: current.average_rating ?? 0,
      before: previous.average_rating ?? 0,
      show: (v) => (v === 0 ? "—" : v.toFixed(1)),
    },
  ];

  return (
    <div className="overflow-x-auto">
      <table className="tl-table">
        <thead>
          <tr>
            <th scope="col">{t("reports.measure")}</th>
            <th scope="col" className="num">{t("reports.thisPeriod")}</th>
            <th scope="col" className="num">{t("reports.previousPeriod")}</th>
            <th scope="col" className="num">{t("reports.change")}</th>
          </tr>
        </thead>
        <tbody>
          {rows.map((row) => {
            const moved = change(row.now, row.before);
            const good = moved && moved.tone !== "flat" && (moved.tone === "up") !== (row.worseWhenUp ?? false);
            return (
              <tr key={row.label}>
                <th scope="row" className="text-left font-medium text-ink">{t(row.label)}</th>
                <td className="num font-semibold text-ink">{row.show(row.now)}</td>
                <td className="num text-ink-muted">{t("reports.before", { value: row.show(row.before) })}</td>
                <td className={`num font-medium ${!moved || moved.tone === "flat" ? "text-ink-muted" : good ? "text-success" : "text-danger"}`}>
                  {moved ? (moved.text === "new" ? t("reports.new") : moved.text) : "—"}
                </td>
              </tr>
            );
          })}
        </tbody>
      </table>
    </div>
  );
}

/**
 * When orders come in: a square per weekday and hour, darker when busier.
 * The branch's own clock. Each square says its count to a screen reader
 * and on hover.
 */
export function BusyHeatmap({ cells, t }: { cells: { day: number; hour: number; orders: number }[]; t: Translator }) {
  const max = Math.max(0, ...cells.map((c) => c.orders));

  if (max === 0) return <p className="py-6 text-center text-sm text-black/65">{t("reports.nothing")}</p>;

  const count = (day: number, hour: number) => cells.find((c) => c.day === day && c.hour === hour)?.orders ?? 0;
  const hours = Array.from({ length: 24 }, (_, h) => h);

  return (
    <div className="overflow-x-auto">
      <table className="border-separate border-spacing-0.5 text-[10px]" aria-label={t("reports.busyHours")}>
        <thead>
          <tr>
            <th />
            {hours.map((h) => (
              <th key={h} scope="col" className="w-5 font-normal text-black/60">
                {h % 3 === 0 ? String(h).padStart(2, "0") : ""}
              </th>
            ))}
          </tr>
        </thead>
        <tbody>
          {[1, 2, 3, 4, 5, 6, 7].map((day) => (
            <tr key={day}>
              <th scope="row" className="pr-1 text-left font-normal text-black/65">
                {t(`offers.day.${day}` as MessageKey)}
              </th>
              {hours.map((h) => {
                const n = count(day, h);
                const label = t("reports.busyCell", { day: t(`offers.day.${day}` as MessageKey), hour: `${String(h).padStart(2, "0")}:00`, count: n });
                return (
                  <td key={h} title={label} aria-label={label} className="h-5 w-5 rounded-sm bg-black/5">
                    {n > 0 && <span className="block h-5 w-5 rounded-sm bg-brand" style={{ opacity: 0.15 + 0.85 * (n / max) }} />}
                  </td>
                );
              })}
            </tr>
          ))}
        </tbody>
      </table>
      <p className="mt-1 text-xs text-black/65">{t("reports.busyHint", { max })}</p>
    </div>
  );
}

/** Average stars per week, with how many ratings each week had. */
export function RatingsTrend({
  weeks,
  t,
  formatDate,
}: {
  weeks: { week_of: string; ratings: number; average: number | null }[];
  t: Translator;
  formatDate: (date: string) => string;
}) {
  if (weeks.every((w) => w.ratings === 0)) return <p className="py-6 text-center text-sm text-black/65">{t("reports.noRatings")}</p>;

  return (
    <ol className="space-y-1.5">
      {weeks.map((week) => (
        <li key={week.week_of} className="flex items-center gap-2 text-sm">
          <span className="w-28 shrink-0 text-black/65">{t("reports.weekOf", { date: formatDate(week.week_of) })}</span>
          <span className="h-2 flex-1 rounded-full bg-black/5">
            {week.average !== null && <span className="block h-2 rounded-full bg-amber-500" style={{ width: `${(week.average / 5) * 100}%` }} />}
          </span>
          <span className="w-24 shrink-0 text-right tabular-nums">
            {week.average === null ? "—" : `${week.average.toFixed(1)} ★`}
            <span className="ml-1 text-xs text-black/60">({week.ratings})</span>
          </span>
        </li>
      ))}
    </ol>
  );
}
