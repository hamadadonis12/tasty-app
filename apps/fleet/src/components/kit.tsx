import { initials } from "@/lib/format";

/**
 * The small parts every redesigned page shares (portal redesign, Dec 2026):
 * the figure cards with their line, pills, avatars and the page header.
 * Plain server-friendly components: no state.
 */

export type Tone = "green" | "amber" | "red" | "blue" | "grey" | "ink";

/** A small line of a series, filled underneath; nothing when there are under two points. */
export function Sparkline({ values, colour = "#FF9930", width = 84, height = 38 }: { values: (number | null)[]; colour?: string; width?: number; height?: number }) {
  const points = values.filter((v): v is number => v !== null);
  if (points.length < 2) return null;
  const max = Math.max(...points);
  const min = Math.min(...points);
  const span = max - min || 1;
  const step = width / (points.length - 1);
  const coords = points.map((v, i) => `${(i * step).toFixed(1)},${(height - 3 - ((v - min) / span) * (height - 6)).toFixed(1)}`).join(" ");

  return (
    <svg width={width} height={height} viewBox={`0 0 ${width} ${height}`} aria-hidden="true" className="shrink-0">
      <polygon points={`0,${height} ${coords} ${width},${height}`} fill={colour} opacity="0.12" />
      <polyline points={coords} fill="none" stroke={colour} strokeWidth="2" strokeLinejoin="round" strokeLinecap="round" />
    </svg>
  );
}

/** One figure card. `dark` is the one that matters most on the page. */
export function Kpi({
  label,
  value,
  note,
  trend,
  dark = false,
  series,
  colour,
}: {
  label: string;
  value: string;
  note?: string | null;
  trend?: "up" | "down" | null;
  dark?: boolean;
  series?: (number | null)[];
  colour?: string;
}) {
  return (
    <section className={`panel kpi ${dark ? "is-dark" : ""}`}>
      <div className="kpi-label">{label}</div>
      <div className="flex items-end justify-between gap-2">
        <div className="min-w-0">
          <div className="kpi-value num">{value}</div>
          {note && (
            <div className={`kpi-note ${trend ?? ""}`}>
              {trend === "up" ? "▲ " : trend === "down" ? "▼ " : ""}
              {note}
            </div>
          )}
        </div>
        {series && <Sparkline values={series} colour={colour ?? (trend === "down" ? "#C4262E" : dark ? "#FF9930" : "#2DA44E")} />}
      </div>
    </section>
  );
}

export function Pill({ tone, children, dot = true }: { tone: Tone; children: React.ReactNode; dot?: boolean }) {
  return <span className={`pill pill-${tone} ${dot ? "" : "no-dot"}`}>{children}</span>;
}

export function Avatar({ name, size = 34 }: { name: string | null | undefined; size?: number }) {
  return (
    <span className="av" style={{ width: size, height: size, fontSize: size > 40 ? 22 : 12 }} aria-hidden="true">
      {initials(name)}
    </span>
  );
}

/** The page's title, one line under it, and the actions on the right. */
export function PageHead({ title, intro, children }: { title: string; intro?: string; children?: React.ReactNode }) {
  return (
    <header className="page-head">
      <div className="min-w-0 flex-1">
        <h1>{title}</h1>
        {intro && <p>{intro}</p>}
      </div>
      {children}
    </header>
  );
}
