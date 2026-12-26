import Link from "next/link";

import { Sparkline } from "@/components/overview-charts";
import type { Delta } from "@/lib/overview";

/** One of the day's four figures, with its change against last week and a small line. */
export function FigureCard({
  label,
  value,
  change,
  delta,
  line,
  color,
  dark = false,
  href,
}: {
  label: string;
  value: string;
  change: string | null;
  delta: Delta | null;
  line: number[];
  color: string;
  dark?: boolean;
  href?: string;
}) {
  const good = delta?.good;
  const tone = good === true ? (dark ? "text-[#7be09a]" : "text-[var(--k-good-strong)]") : good === false ? (dark ? "text-[#ff8a80]" : "text-[var(--k-bad-text)]") : dark ? "text-[#bdb4aa]" : "text-ink-muted";
  const arrow = delta === null || delta.direction === "flat" ? "" : delta.direction === "up" ? "▲ " : "▼ ";
  return (
    <section className={`relative flex flex-col gap-1.5 rounded-2xl px-[18px] py-4 ${dark ? "bg-[var(--kit-dark)] text-white" : "border bg-surface"}`}>
      <h2 className={`m-0 text-[13px] font-semibold ${dark ? "text-[#bdb4aa]" : "text-ink-muted"}`}>
        {href ? (
          <Link href={href} className="after:absolute after:inset-0 after:rounded-2xl">
            {label}
          </Link>
        ) : (
          label
        )}
      </h2>
      <div className="flex items-end justify-between gap-2">
        <div className="min-w-0">
          <p className="m-0 whitespace-nowrap text-[26px] font-extrabold leading-[1.1] tracking-[-0.6px] tabular-nums">{value}</p>
          {change && <p className={`m-0 mt-1 text-xs font-bold ${tone}`}>{arrow + change}</p>}
        </div>
        <Sparkline values={line} color={color} />
      </div>
    </section>
  );
}
