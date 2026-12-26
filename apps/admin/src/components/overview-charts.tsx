/**
 * The overview's small drawings (portal redesign, Dec 2026): a line on each
 * figure card, and orders by hour as two lines, today against the same day
 * last week. Plain SVG drawn on the server; every figure is also written out
 * beside or under it, so nothing is only in the picture.
 */

/** A small line with a soft fill under it, rising left to right. */
export function Sparkline({ values, color, width = 84, height = 38 }: { values: number[]; color: string; width?: number; height?: number }) {
  if (values.length < 2) return <svg width={width} height={height} aria-hidden="true" />;
  const max = Math.max(...values, 1);
  const min = Math.min(...values, 0);
  const span = max - min || 1;
  const step = width / (values.length - 1);
  const points = values.map((v, i) => `${(i * step).toFixed(1)},${(height - 3 - ((v - min) / span) * (height - 6)).toFixed(1)}`);

  return (
    <svg width={width} height={height} viewBox={`0 0 ${width} ${height}`} aria-hidden="true" className="shrink-0">
      <polygon points={`0,${height} ${points.join(" ")} ${width},${height}`} fill={color} opacity="0.14" />
      <polyline points={points.join(" ")} fill="none" stroke={color} strokeWidth="2" strokeLinejoin="round" strokeLinecap="round" />
    </svg>
  );
}

/**
 * Orders in each hour: today in orange with a soft fill, last week dashed in
 * grey behind it, and a dotted line at the current hour.
 */
export function HourLines({
  today,
  before,
  nowHour,
  label,
}: {
  today: number[];
  before: number[];
  /** The hour marked as "now"; null for a finished day. */
  nowHour: number | null;
  label: string;
}) {
  const W = 800;
  const H = 170;
  const max = Math.max(...today, ...before, 1);
  const x = (h: number) => (h / 23) * W;
  const y = (v: number) => H - 8 - (v / max) * (H - 24);
  const line = (values: number[]) => values.map((v, h) => `${x(h).toFixed(1)},${y(v).toFixed(1)}`).join(" ");

  return (
    <svg viewBox={`0 0 ${W} ${H}`} preserveAspectRatio="none" role="img" aria-label={label} className="block h-[170px] w-full">
      {[0.25, 0.5, 0.75].map((f) => (
        <line key={f} x1="0" x2={W} y1={H * f} y2={H * f} stroke="currentColor" strokeOpacity="0.07" vectorEffect="non-scaling-stroke" />
      ))}
      {before.length > 1 && (
        <polyline points={line(before)} fill="none" stroke="#c9c1b8" strokeWidth="2" strokeDasharray="6 5" vectorEffect="non-scaling-stroke" />
      )}
      {today.length > 1 && (
        <>
          <polygon points={`0,${H} ${line(today)} ${x(today.length - 1).toFixed(1)},${H}`} fill="#ff9930" opacity="0.13" />
          <polyline points={line(today)} fill="none" stroke="#ff9930" strokeWidth="3" strokeLinejoin="round" vectorEffect="non-scaling-stroke" />
        </>
      )}
      {nowHour !== null && today.length > nowHour && (
        <>
          <line x1={x(nowHour)} x2={x(nowHour)} y1="0" y2={H} stroke="currentColor" strokeWidth="1.5" strokeDasharray="3 4" vectorEffect="non-scaling-stroke" />
        </>
      )}
    </svg>
  );
}
