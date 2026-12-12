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
  children,
  action,
}: {
  title?: string;
  children: React.ReactNode;
  action?: React.ReactNode;
}) {
  return (
    <section className="rounded-2xl border border-line bg-surface p-4 shadow-sm sm:p-6">
      {(title || action) && (
        <header className="mb-4 flex items-center justify-between gap-3">
          {title && <h2 className="text-base font-semibold text-ink">{title}</h2>}
          {action}
        </header>
      )}
      {children}
    </section>
  );
}

export function Stat({ label, value, hint }: { label: string; value: string; hint?: string }) {
  return (
    <div className="rounded-2xl border border-line bg-surface p-4 shadow-sm sm:p-5">
      <p className="text-sm font-medium text-black/60">{label}</p>
      <p className="mt-2 text-3xl font-semibold tracking-tight tabular-nums text-ink">{value}</p>
      {hint && <p className="mt-1 text-xs text-black/60">{hint}</p>}
    </div>
  );
}

const TONES = {
  neutral: "bg-muted text-black/70 ring-black/10",
  good: "bg-emerald-50 text-emerald-800 ring-emerald-600/20",
  warn: "bg-amber-50 text-amber-800 ring-amber-600/25",
  bad: "bg-red-50 text-red-800 ring-red-600/20",
  info: "bg-sky-50 text-sky-800 ring-sky-600/20",
} as const;

export function Pill({
  children,
  tone = "neutral",
}: {
  children: React.ReactNode;
  tone?: keyof typeof TONES;
}) {
  return (
    <span className={`inline-flex items-center gap-1 whitespace-nowrap rounded-full px-2 py-0.5 text-xs font-medium ring-1 ring-inset ${TONES[tone]}`}>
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

export function Empty({ title, detail }: { title: string; detail?: string }) {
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

export function Table({
  head,
  children,
}: {
  head: React.ReactNode;
  children: React.ReactNode;
}) {
  return (
    <div className="overflow-x-auto rounded-xl border border-line">
      <table className="w-full min-w-[640px] border-collapse text-sm">
        <thead className="border-b border-line bg-muted/60 text-left text-xs font-medium text-black/60 [&_th]:py-2.5 [&_th:first-child]:pl-3">{head}</thead>
        <tbody className="divide-y divide-line [&_td:first-child]:pl-3 [&_tr:hover]:bg-muted/40">{children}</tbody>
      </table>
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
