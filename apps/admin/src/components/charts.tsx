/**
 * Small charts, drawn as plain SVG and HTML on the server.
 *
 * No chart library: these are bars, and a library would ship a hundred
 * kilobytes of JavaScript to draw them. Every value comes from the API;
 * nothing is smoothed, projected or filled in beyond the zero days and
 * hours the API itself reports.
 *
 * Colours are the chart tokens in globals.css (admin design close-out): one
 * solid blue for the figure being read and a grey for what it is compared
 * with, each with a dark-mode value. Orange is kept for buttons. Hovering a
 * bar shows its exact value, and each chart can also be read as a table
 * ("Show as a table"), so nothing depends on seeing the colours.
 */

export type DayPoint = { date: string; value: number };

/** A bar with rounded top corners, standing on the baseline. */
function barPath(x: number, y: number, width: number, height: number, radius = 3): string {
  if (height <= 0) return "";
  const r = Math.min(radius, width / 2, height);
  const bottom = y + height;
  return `M${x},${bottom}V${y + r}Q${x},${y} ${x + r},${y}H${x + width - r}Q${x + width},${y} ${x + width},${y + r}V${bottom}Z`;
}

/** The figures of a chart as a table, folded away under the chart. */
function DataTable({ label, columns, rows }: { label: string; columns: string[]; rows: string[][] }) {
  return (
    <details className="mt-3 text-xs text-black/60">
      <summary className="inline-flex min-h-8 items-center rounded hover:text-ink">{label}</summary>
      <div className="mt-2 max-h-64 overflow-auto rounded-lg border border-line">
        <table className="w-full text-left tabular-nums">
          <thead className="sticky top-0 bg-muted">
            <tr>
              {columns.map((c) => (
                <th key={c} scope="col" className="px-2 py-1.5">
                  {c}
                </th>
              ))}
            </tr>
          </thead>
          <tbody className="divide-y divide-line">
            {rows.map((row) => (
              <tr key={row[0]}>
                {row.map((cell, i) => (
                  <td key={i} className="px-2 py-1 text-ink">
                    {cell}
                  </td>
                ))}
              </tr>
            ))}
          </tbody>
        </table>
      </div>
    </details>
  );
}

/** Daily bars, the latest day labelled, with a top line for the highest value. */
export function DailyBars({
  points,
  format,
  formatDate,
  todayLabel,
  emptyLabel,
  tableLabel,
  columns,
}: {
  points: DayPoint[];
  format: (value: number) => string;
  /** "2026-11-30" → "30 nov." in the portal's language. */
  formatDate: (date: string) => string;
  todayLabel: string;
  emptyLabel: string;
  /** "Show as a table"; the table is left out without it. */
  tableLabel?: string;
  /** The table's two column names: day and figure. */
  columns?: [string, string];
}) {
  const max = Math.max(0, ...points.map((p) => p.value));

  if (points.length === 0 || max === 0) {
    return <p className="py-10 text-center text-sm text-black/65">{emptyLabel}</p>;
  }

  const width = 640;
  const height = 180;
  const top = 18;
  const gap = 4;
  const bar = (width - gap * (points.length - 1)) / points.length;
  const last = points.length - 1;
  const label = formatDate;

  return (
    <figure className="w-full">
      <div className="mb-1 flex justify-between text-xs text-black/65 tabular-nums">
        <span>{format(max)}</span>
      </div>
      <svg
        viewBox={`0 0 ${width} ${height}`}
        className="h-44 w-full overflow-visible"
        preserveAspectRatio="none"
        role="img"
        aria-label={points.map((p) => `${label(p.date)}: ${format(p.value)}`).join(", ")}
      >
        <line x1="0" x2={width} y1={top} y2={top} className="stroke-chart-grid" strokeDasharray="3 3" vectorEffect="non-scaling-stroke" />
        <line x1="0" x2={width} y1={(top + height) / 2} y2={(top + height) / 2} className="stroke-chart-grid" strokeDasharray="3 3" vectorEffect="non-scaling-stroke" />
        {points.map((p, i) => {
          const h = Math.max(p.value > 0 ? 3 : 0, ((height - top) * p.value) / max);
          return (
            <g key={p.date} className="group">
              {/* A wider invisible target, so the bar is easy to hover. */}
              <rect x={i * (bar + gap) - gap / 2} y={0} width={bar + gap} height={height} fill="transparent">
                <title>{`${label(p.date)} · ${format(p.value)}`}</title>
              </rect>
              <path
                d={barPath(i * (bar + gap), height - h, bar, h)}
                className="pointer-events-none fill-chart-1 transition-opacity group-hover:opacity-80"
              />
            </g>
          );
        })}
        <line x1="0" x2={width} y1={height - 0.5} y2={height - 0.5} className="stroke-line-strong" vectorEffect="non-scaling-stroke" />
      </svg>
      <figcaption className="mt-2 flex justify-between text-xs text-black/65 tabular-nums">
        <span>{label(points[0].date)}</span>
        <span>{label(points[Math.floor(last / 2)].date)}</span>
        <span className="font-medium text-black/75">
          {todayLabel} · {format(points[last].value)}
        </span>
      </figcaption>
      {tableLabel && columns && (
        <DataTable label={tableLabel} columns={columns} rows={points.map((p) => [label(p.date), format(p.value)])} />
      )}
    </figure>
  );
}

/**
 * Orders in each hour of today, with the same weekday last week behind them
 * as grey bars. Today stops at the current hour; last week shows the whole
 * day, so the rest of today can be read against it.
 */
export function HourlyBars({
  today,
  compare,
  labels,
}: {
  today: { hour: number; orders: number }[];
  compare: { hour: number; orders: number }[];
  labels: { today: string; compare: string; empty: string; table: string; hour: string; hourLabel: (hour: number) => string };
}) {
  const byHour = (list: { hour: number; orders: number }[]) => new Map(list.map((h) => [h.hour, h.orders]));
  const a = byHour(today);
  const b = byHour(compare);
  const max = Math.max(0, ...today.map((h) => h.orders), ...compare.map((h) => h.orders));

  if (max === 0) {
    return <p className="py-10 text-center text-sm text-black/65">{labels.empty}</p>;
  }

  const width = 720;
  const height = 180;
  const top = 12;
  const slot = width / 24;
  const bar = slot * 0.62;
  const hours = Array.from({ length: 24 }, (_, h) => h);
  const scale = (n: number) => ((height - top) * n) / max;

  return (
    <figure className="w-full">
      <div className="mb-2 flex flex-wrap items-center justify-between gap-2 text-xs text-black/65">
        <span className="tabular-nums">{max}</span>
        <span className="flex items-center gap-4">
          <span className="inline-flex items-center gap-1.5">
            <span aria-hidden="true" className="h-2.5 w-2.5 rounded-sm bg-chart-1" />
            {labels.today}
          </span>
          <span className="inline-flex items-center gap-1.5">
            <span aria-hidden="true" className="h-2.5 w-2.5 rounded-sm bg-chart-compare" />
            {labels.compare}
          </span>
        </span>
      </div>
      <svg
        viewBox={`0 0 ${width} ${height}`}
        className="h-44 w-full overflow-visible"
        preserveAspectRatio="none"
        role="img"
        aria-label={hours
          .filter((h) => a.has(h) || b.has(h))
          .map((h) => `${labels.hourLabel(h)}: ${a.get(h) ?? "—"} / ${b.get(h) ?? "—"}`)
          .join(", ")}
      >
        <line x1="0" x2={width} y1={top} y2={top} className="stroke-chart-grid" strokeDasharray="3 3" vectorEffect="non-scaling-stroke" />
        <line x1="0" x2={width} y1={(top + height) / 2} y2={(top + height) / 2} className="stroke-chart-grid" strokeDasharray="3 3" vectorEffect="non-scaling-stroke" />
        {hours.map((h) => {
          const x = h * slot + (slot - bar) / 2;
          const past = b.get(h) ?? 0;
          const now = a.get(h);
          const hNow = now === undefined ? 0 : Math.max(now > 0 ? 2 : 0, scale(now));
          const hPast = Math.max(past > 0 ? 2 : 0, scale(past));
          return (
            <g key={h} className="group">
              <rect x={h * slot} y={0} width={slot} height={height} fill="transparent">
                <title>{`${labels.hourLabel(h)} · ${labels.today}: ${now ?? "—"} · ${labels.compare}: ${past}`}</title>
              </rect>
              {/* Last week behind, slightly wider; today in front. */}
              <path d={barPath(x - 2, height - hPast, bar + 4, hPast)} className="pointer-events-none fill-chart-compare opacity-60" />
              <path d={barPath(x + 2, height - hNow, bar - 4, hNow)} className="pointer-events-none fill-chart-1 group-hover:opacity-80" />
            </g>
          );
        })}
        <line x1="0" x2={width} y1={height - 0.5} y2={height - 0.5} className="stroke-line-strong" vectorEffect="non-scaling-stroke" />
      </svg>
      <figcaption className="mt-2 flex justify-between text-xs text-black/65 tabular-nums">
        {[0, 6, 12, 18, 23].map((h) => (
          <span key={h}>{labels.hourLabel(h)}</span>
        ))}
      </figcaption>
      <DataTable
        label={labels.table}
        columns={[labels.hour, labels.today, labels.compare]}
        rows={hours
          .filter((h) => a.has(h) || b.has(h))
          .map((h) => [labels.hourLabel(h), a.has(h) ? String(a.get(h)) : "—", String(b.get(h) ?? 0)])}
      />
    </figure>
  );
}

/** A ranked list with proportional bars, e.g. best-selling dishes. */
export function RankedBars({
  rows,
  emptyLabel,
}: {
  rows: { label: string; value: number; detail: string }[];
  emptyLabel: string;
}) {
  const max = Math.max(0, ...rows.map((r) => r.value));

  if (rows.length === 0 || max === 0) {
    return <p className="py-6 text-center text-sm text-black/65">{emptyLabel}</p>;
  }

  return (
    <ol className="space-y-3">
      {rows.map((row, i) => (
        <li key={row.label}>
          <div className="flex items-baseline justify-between gap-3 text-sm">
            <span className="min-w-0 truncate">
              <span className="mr-2 tabular-nums text-black/65">{i + 1}</span>
              {row.label}
            </span>
            <span className="shrink-0 tabular-nums text-black/60">{row.detail}</span>
          </div>
          <div className="mt-1.5 h-2 rounded-full bg-muted">
            <div className="h-2 rounded-full bg-chart-1" style={{ width: `${Math.max(4, (row.value / max) * 100)}%` }} />
          </div>
        </li>
      ))}
    </ol>
  );
}
