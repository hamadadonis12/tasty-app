/**
 * The portal's small vocabulary of surfaces (docs/product/portal-design-2026.md).
 *
 * A restaurant portal is read in a kitchen, often on a propped-up tablet with
 * flour on the screen, so what matters is contrast and target size. Panels
 * are paper on the steel page with a hairline edge and no shadow; colour is
 * kept for meaning.
 */

/** Button looks, as class names, for the few places that are links or labels rather than <button>. */
export const BUTTON = {
  primary:
    "inline-flex min-h-10 items-center justify-center gap-2 rounded-control bg-primary px-4 text-sm font-semibold text-on-primary disabled:opacity-50",
  secondary:
    "inline-flex min-h-10 items-center justify-center gap-2 rounded-control border border-line-strong bg-surface px-4 text-sm font-medium text-ink hover:bg-muted disabled:opacity-50",
  quiet:
    "inline-flex min-h-10 items-center justify-center gap-2 rounded-control px-3 text-sm font-medium text-ink-muted hover:bg-muted hover:text-ink disabled:opacity-50",
  danger:
    "inline-flex min-h-10 items-center justify-center gap-2 rounded-control border border-red-300 bg-surface px-4 text-sm font-medium text-danger hover:bg-danger-soft disabled:opacity-50",
} as const;

/** A text field's look, for the forms that are not yet built from <Field>. */
export const INPUT = "min-h-10 w-full rounded-control border border-line-strong bg-surface px-3 text-[0.9375rem]";

/**
 * The top of a page: its title, a quiet line under it when needed, and the
 * page's own actions on the right. No word above the title.
 */
export function PageHeader({
  title,
  detail,
  actions,
  children,
}: {
  title: React.ReactNode;
  detail?: React.ReactNode;
  actions?: React.ReactNode;
  children?: React.ReactNode;
}) {
  return (
    <header className="space-y-3">
      <div className="flex flex-wrap items-end justify-between gap-x-4 gap-y-3">
        <div className="min-w-0">
          <h1 className="tl-title">{title}</h1>
          {detail && <p className="mt-1 text-sm text-ink-muted">{detail}</p>}
        </div>
        {actions && <div className="flex flex-wrap items-center gap-2">{actions}</div>}
      </div>
      {children}
    </header>
  );
}

export function Card({
  title,
  children,
  action,
  detail,
  flush = false,
}: {
  title?: string;
  children: React.ReactNode;
  action?: React.ReactNode;
  /** One quiet line under the title. */
  detail?: React.ReactNode;
  /** No inner padding, for a table or a list that runs to the edges. */
  flush?: boolean;
}) {
  return (
    <section className="rounded-panel border bg-surface">
      {(title || action) && (
        <header className={`flex flex-wrap items-start justify-between gap-3 ${flush ? "border-b border-line px-4 py-3 sm:px-5" : "px-4 pt-4 sm:px-5"}`}>
          <div className="min-w-0">
            {title && <h2 className="text-base font-extrabold leading-snug text-ink">{title}</h2>}
            {detail && <p className="mt-0.5 text-sm text-ink-muted">{detail}</p>}
          </div>
          {action}
        </header>
      )}
      <div className={flush ? "" : title || action ? "px-4 pb-4 pt-3 sm:px-5 sm:pb-5" : "p-4 sm:p-5"}>{children}</div>
    </section>
  );
}

/** One figure with its name, in a sentence-case line. Kept quiet: no card, no capitals. */
export function Stat({ label, value, hint }: { label: string; value: string; hint?: string }) {
  return (
    <div className="min-w-0">
      <p className="text-[13px] font-semibold text-ink-muted">{label}</p>
      <p className="tl-display mt-0.5 text-[26px] font-extrabold tracking-[-0.6px] text-ink">{value}</p>
      {hint && <p className="mt-0.5 text-xs font-bold text-ink-subtle">{hint}</p>}
    </div>
  );
}

/**
 * A figure card of the approved design (portal redesign, Dec 2026): the
 * label, the figure, a line under it with an arrow when it went up or down,
 * and a small line of the series on the right. `dark` for the one that
 * matters most on the page.
 */
export function Kpi({
  label,
  value,
  note,
  trend,
  dark = false,
  series,
}: {
  label: string;
  value: string;
  note?: string | null;
  trend?: "up" | "down" | null;
  dark?: boolean;
  series?: (number | null)[];
}) {
  const colour = trend === "down" ? (dark ? "text-[#ff8a80]" : "text-danger") : dark ? "text-[#7fe3a0]" : "text-success";
  return (
    <section className={`rounded-panel border bg-surface tl-kpi ${dark ? "is-dark" : ""}`}>
      <div className="tl-kpi-label">{label}</div>
      <div className="flex items-end justify-between gap-2">
        <div className="min-w-0">
          <div className="tl-kpi-value">{value}</div>
          {note && (
            <div className={`mt-1 text-xs font-bold ${trend ? colour : dark ? "text-[#bdb4aa]" : "text-ink-muted"}`}>
              {trend === "up" ? "▲ " : trend === "down" ? "▼ " : ""}
              {note}
            </div>
          )}
        </div>
        {series && <Sparkline values={series} colour={trend === "down" ? "#C4262E" : "#FF9930"} />}
      </div>
    </section>
  );
}

/** A small line of a series, filled underneath; nothing under two points. */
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

const TONES = {
  neutral: "bg-muted text-ink-muted",
  good: "bg-success-soft text-success",
  warn: "bg-warning-soft text-warning",
  bad: "bg-danger-soft text-danger",
  info: "bg-info-soft text-info",
  brand: "bg-brand-soft text-brand-text",
} as const;

export type Tone = keyof typeof TONES;

export function Pill({
  children,
  tone = "neutral",
  dot = true,
}: {
  children: React.ReactNode;
  tone?: Tone;
  /** The small round mark before the words, as the design draws its pills. */
  dot?: boolean;
}) {
  return (
    <span className={`inline-flex items-center gap-1.5 whitespace-nowrap rounded-full px-2.5 py-0.5 text-xs font-bold leading-[18px] ${TONES[tone]}`}>
      {dot && <span aria-hidden="true" className="h-1.5 w-1.5 shrink-0 rounded-full bg-current" />}
      {children}
    </span>
  );
}

/** A small round mark before a word: basil for open, tomato for paused, and so on. */
export function Dot({ tone = "neutral" }: { tone?: Tone }) {
  const colour = {
    neutral: "bg-ink-subtle",
    good: "bg-success",
    warn: "bg-warning",
    bad: "bg-danger",
    info: "bg-info",
    brand: "bg-brand",
  }[tone];
  return <span aria-hidden="true" className={`inline-block h-2 w-2 shrink-0 rounded-full ${colour}`} />;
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
    <div role="alert" className="rounded-control border border-red-200 bg-danger-soft px-3 py-2.5 text-sm">
      <p className="font-semibold text-danger">{title}</p>
      {detail && <p className="mt-0.5 text-ink">{detail}</p>}
    </div>
  );
}

/**
 * One field's problem, written right under it (staging report, items 13 and
 * 14). Give the input `aria-describedby={id}` and `aria-invalid` so a screen
 * reader reads the message with the field.
 */
export function FieldError({ id, message }: { id: string; message: string | null | undefined }) {
  if (!message) return null;
  return (
    <p id={id} className="mt-1 basis-full text-[0.8125rem] font-medium text-danger">
      {message}
    </p>
  );
}

/** A label above its field, help under it, the error under that. */
export function Field({
  label,
  htmlFor,
  help,
  error,
  errorId,
  children,
}: {
  label: React.ReactNode;
  htmlFor: string;
  help?: React.ReactNode;
  error?: string | null;
  errorId?: string;
  children: React.ReactNode;
}) {
  return (
    <div className="space-y-1.5">
      <label htmlFor={htmlFor} className="block text-sm font-medium text-ink">
        {label}
      </label>
      {children}
      {help && <p className="text-[0.8125rem] text-ink-subtle">{help}</p>}
      <FieldError id={errorId ?? `${htmlFor}-error`} message={error} />
    </div>
  );
}

/** An empty list says what to do next, in a line or two. No illustration. */
export function Empty({ title, detail, action }: { title: string; detail?: string; action?: React.ReactNode }) {
  return (
    <div className="rounded-panel border border-dashed border-line-strong px-5 py-8 text-center">
      <p className="font-medium text-ink">{title}</p>
      {detail && <p className="mx-auto mt-1 max-w-md text-sm text-ink-muted">{detail}</p>}
      {action && <div className="mt-4 flex justify-center">{action}</div>}
    </div>
  );
}

/**
 * Shown wherever "All branches" removes an action.
 *
 * The combined view is a read: an edit made there would have to pick a branch
 * on the customer's behalf, and the one it picked would be invisible.
 */
export function ReadOnlyNotice({ text }: { text: string }) {
  return (
    <div className="rounded-control border border-amber-200 bg-warning-soft px-3 py-2.5 text-sm text-ink">
      {text}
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
