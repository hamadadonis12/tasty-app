/**
 * Two small charts, drawn as plain SVG and HTML on the server.
 *
 * No chart library: these are bars, and a library would ship a hundred
 * kilobytes of JavaScript to a kitchen tablet to draw them. Every value comes
 * from the API; nothing is smoothed, projected or filled in beyond the zero
 * days the API itself reports.
 */

export type DayPoint = { date: string; value: number };

/** Daily bars with the latest day highlighted, a max line and date labels. */
export function DailyBars({
  points,
  format,
  formatDate,
  todayLabel,
  emptyLabel,
  highlight,
}: {
  /** The date drawn in saffron; the last day when not given. */
  highlight?: string;
  points: DayPoint[];
  format: (value: number) => string;
  /** "2026-11-30" → "30 nov." in the portal's language. */
  formatDate: (date: string) => string;
  todayLabel: string;
  emptyLabel: string;
}) {
  const max = Math.max(0, ...points.map((p) => p.value));

  if (points.length === 0 || max === 0) {
    return <p className="py-10 text-center text-sm text-ink-subtle">{emptyLabel}</p>;
  }

  const width = 640;
  const height = 120;
  const top = 18;
  const gap = 6;
  const bar = (width - gap * (points.length - 1)) / points.length;
  const last = points.length - 1;
  const label = formatDate;

  return (
    <figure className="w-full">
      <div className="mb-1 flex justify-between text-xs text-ink-subtle">
        <span>{format(max)}</span>
      </div>
      <svg
        viewBox={`0 0 ${width} ${height}`}
        className="h-28 w-full"
        preserveAspectRatio="none"
        role="img"
        aria-label={points.map((p) => `${label(p.date)}: ${format(p.value)}`).join(", ")}
      >
        <line x1="0" x2={width} y1={top} y2={top} stroke="currentColor" strokeOpacity="0.08" />
        <line x1="0" x2={width} y1={(top + height) / 2} y2={(top + height) / 2} stroke="currentColor" strokeOpacity="0.06" />
        <line x1="0" x2={width} y1={height - 0.5} y2={height - 0.5} stroke="currentColor" strokeOpacity="0.15" />
        {points.map((p, i) => {
          const h = Math.max(p.value > 0 ? 3 : 0, ((height - top) * p.value) / max);
          return (
            <rect
              key={p.date}
              x={i * (bar + gap)}
              y={height - h}
              width={bar}
              height={h}
              rx="2"
              className={(highlight ? p.date === highlight : i === last) ? "fill-brand" : "fill-ink/20"}
            >
              <title>{`${label(p.date)}: ${format(p.value)}`}</title>
            </rect>
          );
        })}
      </svg>
      <figcaption className="mt-2 flex justify-between text-xs text-ink-subtle tabular-nums">
        <span>{label(points[0].date)}</span>
        <span>{label(points[Math.floor(last / 2)].date)}</span>
        <span className="font-medium text-ink-muted">{todayLabel}</span>
      </figcaption>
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
    return <p className="py-6 text-center text-sm text-ink-subtle">{emptyLabel}</p>;
  }

  return (
    <ol className="space-y-3">
      {rows.map((row, i) => (
        <li key={row.label}>
          <div className="flex items-baseline justify-between gap-3 text-sm">
            <span className="min-w-0 truncate">
              <span className="mr-2 tabular-nums text-ink-subtle">{i + 1}</span>
              {row.label}
            </span>
            <span className="shrink-0 tabular-nums text-ink-subtle">{row.detail}</span>
          </div>
          <div className="mt-1.5 h-2 rounded-full bg-black/5">
            <div className="h-2 rounded-full bg-brand" style={{ width: `${Math.max(4, (row.value / max) * 100)}%` }} />
          </div>
        </li>
      ))}
    </ol>
  );
}
