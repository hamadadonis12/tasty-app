import Link from "next/link";

/**
 * The portal's small vocabulary of surfaces.
 *
 * Kept deliberately plain. This console is read on a laptop by somebody
 * deciding whether to suspend a restaurant or cancel a delivery already on the
 * road, so what matters is that the numbers are legible and the destructive
 * buttons do not look like the harmless ones.
 */

export function Card({
  title,
  description,
  children,
  action,
  flush = false,
}: {
  title?: string;
  /** One line under the title saying what the card is for. */
  description?: string;
  children: React.ReactNode;
  action?: React.ReactNode;
  /** No inner padding, for a table or a map that runs to the edges. */
  flush?: boolean;
}) {
  return (
    <section data-card={flush ? "flush" : ""} className={`rounded-2xl border border-line bg-surface ${flush ? "overflow-hidden" : "p-5 sm:p-6"}`}>
      {(title || action) && (
        <header className={`flex flex-wrap items-start justify-between gap-3 ${flush ? "border-b border-line px-4 py-3 sm:px-6" : "mb-4"}`}>
          <div className="min-w-0">
            {title && <h2 className="text-base font-semibold tracking-[-0.01em] text-ink">{title}</h2>}
            {description && <p className="mt-0.5 text-sm text-black/60">{description}</p>}
          </div>
          {action}
        </header>
      )}
      {children}
    </section>
  );
}

/**
 * A figure tile. With `delta`, a small line under the figure compares it
 * with an earlier one ("+12% vs last Wednesday"); its colour says whether
 * the change is good or bad, and an arrow says which way it went, so the
 * colour is never the only signal. With `href`, the whole tile opens the
 * page behind the figure.
 */
export function Stat({
  label,
  value,
  hint,
  delta,
  href,
  tone,
}: {
  label: string;
  value: string;
  hint?: string;
  delta?: { text: string; direction: "up" | "down" | "flat"; good: boolean | null };
  href?: string;
  /** A figure that needs a person (late orders) gets a coloured edge. */
  tone?: "warn" | "bad";
}) {
  const edge = tone === "bad" ? "border-l-4 border-l-red-600" : tone === "warn" ? "border-l-4 border-l-amber-500" : "";
  const body = (
    <>
      <p className="text-[13px] text-black/60">{label}</p>
      <p className="mt-1 text-[26px] font-semibold leading-tight tracking-[-0.02em] tabular-nums text-ink">{value}</p>
      {delta && (
        <p
          className={`mt-1 inline-flex items-center gap-1 text-xs font-medium ${
            delta.good === null || delta.direction === "flat" ? "text-black/60" : delta.good ? "text-success" : "text-danger"
          }`}
        >
          <span aria-hidden="true">{delta.direction === "up" ? "▲" : delta.direction === "down" ? "▼" : "●"}</span>
          {delta.text}
        </p>
      )}
      {hint && <p className="mt-1 text-xs text-black/60">{hint}</p>}
    </>
  );
  const box = `block rounded-2xl border border-line bg-surface px-5 py-4 ${edge}`;

  return href ? (
    <a href={href} className={`${box} transition-colors hover:border-line-strong hover:bg-muted/40`}>
      {body}
    </a>
  ) : (
    <div className={box}>{body}</div>
  );
}

// Labels (portal design 2027): a tinted block with strong text, no outline.
const TONES = {
  neutral: "bg-muted text-black/75",
  good: "bg-[var(--tl-success-soft)] text-success",
  warn: "bg-[var(--tl-warning-soft)] text-warning",
  bad: "bg-[var(--tl-danger-soft)] text-danger",
  info: "bg-[var(--tl-info-soft)] text-info",
} as const;

export function Pill({
  children,
  tone = "neutral",
}: {
  children: React.ReactNode;
  tone?: keyof typeof TONES;
}) {
  return (
    <span className={`inline-flex items-center gap-1 whitespace-nowrap rounded-lg px-2 py-0.5 text-xs font-semibold ${TONES[tone]}`}>
      {children}
    </span>
  );
}

/**
 * What went wrong, where it went wrong.
 *
 * Deliberately not a toast. A write that failed has to stay on screen next to
 * the thing that failed: a notification that disappears after four seconds is
 * how somebody believes a price was saved when it was not.
 */
export function ErrorPanel({ title, detail }: { title: string; detail?: string }) {
  return (
    <div role="alert" className="rounded-xl border border-red-200 border-l-4 border-l-red-600 bg-red-50 p-3 text-sm">
      <p className="font-semibold text-red-900">{title}</p>
      {detail && <p className="mt-1 text-red-800">{detail}</p>}
    </div>
  );
}

export function Empty({ title, detail, action }: { title: string; detail?: string; action?: React.ReactNode }) {
  return (
    <div className="flex flex-col items-center rounded-xl border border-dashed border-line-strong bg-muted/40 px-6 py-10 text-center">
      <span aria-hidden="true" className="mb-3 inline-flex h-10 w-10 items-center justify-center rounded-full bg-surface text-black/50 ring-1 ring-line">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="1.75" strokeLinecap="round" strokeLinejoin="round">
          <path d="M22 12h-6l-2 3h-4l-2-3H2" />
          <path d="M5.45 5.11 2 12v6a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2v-6l-3.45-6.89A2 2 0 0 0 16.76 4H7.24a2 2 0 0 0-1.79 1.11z" />
        </svg>
      </span>
      <p className="font-medium text-ink">{title}</p>
      {detail && <p className="mt-1 max-w-sm text-sm text-black/60">{detail}</p>}
      {action && <div className="mt-4">{action}</div>}
    </div>
  );
}

/**
 * A row of numbers that all came from one call.
 *
 * Grouped so a reader can tell at a glance which figures move together, and
 * so a failed call takes out the whole group rather than leaving one stale
 * number beside five fresh ones.
 */
export function StatRow({ children }: { children: React.ReactNode }) {
  return <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">{children}</div>;
}

/**
 * A table in a bordered box. The heading row stays in view while the rows
 * scroll: long lists scroll inside the box (at most about two thirds of the
 * screen tall), so the column names are always above the row being read.
 */
export function Table({
  head,
  children,
  caption,
}: {
  head: React.ReactNode;
  children: React.ReactNode;
  /** Read out by screen readers; not shown. */
  caption?: string;
}) {
  return (
    <div className="max-h-[70vh] overflow-auto rounded-xl border border-line bg-surface" data-table="">
      <table className="w-full min-w-[640px] border-collapse text-[13.5px]">
        {caption && <caption className="sr-only">{caption}</caption>}
        <thead className="sticky top-0 z-10 bg-surface text-left text-xs font-medium text-black/60 shadow-[inset_0_-1px_0_var(--tl-border)] [&_th]:px-3 [&_th]:py-3 [&_th]:font-medium [&_th:first-child]:pl-4 [&_th:last-child]:pr-4">{head}</thead>
        <tbody className="divide-y divide-line [&_td]:px-3 [&_td]:py-3 [&_td:first-child]:pl-4 [&_td:last-child]:pr-4 [&_tr:hover]:bg-muted/50">{children}</tbody>
      </table>
    </div>
  );
}

/** A list or panel still loading: grey rows in the shape of a table. */
export function LoadingRows({ rows = 6, label }: { rows?: number; label: string }) {
  return (
    <div role="status" aria-live="polite" className="space-y-2">
      <span className="sr-only">{label}</span>
      {Array.from({ length: rows }, (_, i) => (
        <Skeleton key={i} className="h-10 w-full" />
      ))}
    </div>
  );
}

/**
 * A grey block standing in for content that is still loading, so the page
 * keeps its shape instead of jumping when the numbers arrive.
 */
export function Skeleton({ className = "h-4 w-full" }: { className?: string }) {
  return <div aria-hidden="true" className={`tl-skeleton ${className}`} />;
}

const AVATAR_TINTS = ["#ffe8d1", "#e3f1e7", "#e6ecfa", "#f6e4f0", "#efeadf", "#e2f2f5", "#fce9e2", "#ece8f8", "#e8f0dc"];

/** Two letters for a name: "Burger Lab" -> "BL", "+243 81..." -> "#". */
export function initials(name: string): string {
  const words = name.split(/\s+/).filter((w) => /\p{L}/u.test(w[0] ?? ""));
  if (words.length === 0) return "#";
  return ((words[0][0] ?? "") + (words[1]?.[0] ?? "")).toUpperCase();
}

/**
 * A person or business in a list (portal design 2027): a tinted square of
 * initials, the name, and a quieter second line. The tint comes from the
 * name, so the same name always has the same colour.
 */
export function Who({ name, detail, href, size = 34 }: { name: string; detail?: React.ReactNode; href?: string; size?: number }) {
  let hash = 0;
  for (const c of name) hash = (hash * 31 + c.charCodeAt(0)) >>> 0;
  const tint = AVATAR_TINTS[hash % AVATAR_TINTS.length];
  const title = href ? (
    <Link href={href} className="font-semibold text-ink hover:underline">
      {name}
    </Link>
  ) : (
    <span className="font-semibold text-ink">{name}</span>
  );
  return (
    <span className="flex min-w-0 items-center gap-3">
      <span
        aria-hidden="true"
        style={{ width: size, height: size, background: tint }}
        className="flex shrink-0 items-center justify-center rounded-[10px] text-xs font-bold text-[#0e0f11]"
      >
        {initials(name)}
      </span>
      <span className="min-w-0">
        <span className="block truncate">{title}</span>
        {detail && <span className="block truncate text-xs text-black/60">{detail}</span>}
      </span>
    </span>
  );
}

/**
 * Key figures of a page in one joined strip (portal design 2027). Each figure
 * may open a filtered list.
 */
export function StatStrip({
  items,
  label,
}: {
  label: string;
  items: { label: string; value: string; tone?: "good" | "warn" | "bad"; hint?: string; href?: string }[];
}) {
  const colour = { good: "text-success", warn: "text-warning", bad: "text-danger" } as const;
  return (
    <section aria-label={label} className={`grid ${items.length === 3 ? "grid-cols-3" : "grid-cols-2"} gap-px overflow-hidden rounded-2xl border border-line bg-line tabular-nums ${items.length === 3 ? "md:grid-cols-3" : items.length >= 5 ? "md:grid-cols-5" : "md:grid-cols-4"}`}>
      {items.map((item) => {
        const body = (
          <>
            <span className="block text-[13px] text-black/60">{item.label}</span>
            <span className={`mt-0.5 block text-[26px] font-semibold leading-tight tracking-[-0.02em] ${item.tone ? colour[item.tone] : "text-ink"}`}>
              {item.value}
            </span>
            {item.hint && <span className="mt-0.5 block text-xs text-black/60">{item.hint}</span>}
          </>
        );
        return item.href ? (
          <Link key={item.label} href={item.href} className="block bg-surface px-5 py-4 hover:bg-muted/60">
            {body}
          </Link>
        ) : (
          <div key={item.label} className="bg-surface px-5 py-4">
            {body}
          </div>
        );
      })}
    </section>
  );
}
