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
    <section className="rounded-2xl border border-black/10 bg-white p-4 shadow-sm sm:p-5">
      {(title || action) && (
        <header className="mb-3 flex items-center justify-between gap-3">
          {title && <h2 className="text-base font-semibold">{title}</h2>}
          {action}
        </header>
      )}
      {children}
    </section>
  );
}

export function Stat({ label, value, hint }: { label: string; value: string; hint?: string }) {
  return (
    <div className="rounded-2xl border border-black/10 bg-white p-4">
      <p className="text-xs uppercase tracking-wide text-black/50">{label}</p>
      <p className="mt-1 text-2xl font-semibold tabular-nums">{value}</p>
      {hint && <p className="mt-1 text-xs text-black/50">{hint}</p>}
    </div>
  );
}

const TONES = {
  neutral: "bg-black/5 text-black/70",
  good: "bg-emerald-100 text-emerald-900",
  warn: "bg-amber-100 text-amber-900",
  bad: "bg-red-100 text-red-900",
  info: "bg-sky-100 text-sky-900",
} as const;

export function Pill({
  children,
  tone = "neutral",
}: {
  children: React.ReactNode;
  tone?: keyof typeof TONES;
}) {
  return (
    <span className={`inline-flex rounded-full px-2 py-0.5 text-xs font-medium ${TONES[tone]}`}>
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
    <div role="alert" className="rounded-xl border border-red-200 bg-red-50 p-3 text-sm">
      <p className="font-semibold text-red-900">{title}</p>
      {detail && <p className="mt-1 text-red-800">{detail}</p>}
    </div>
  );
}

export function Empty({ title, detail }: { title: string; detail?: string }) {
  return (
    <div className="rounded-xl border border-dashed border-black/15 p-6 text-center">
      <p className="font-medium">{title}</p>
      {detail && <p className="mt-1 text-sm text-black/60">{detail}</p>}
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
    <div className="overflow-x-auto">
      <table className="w-full min-w-[640px] border-collapse text-sm">
        <thead className="text-left text-xs uppercase tracking-wide text-black/50">{head}</thead>
        <tbody className="divide-y divide-black/5">{children}</tbody>
      </table>
    </div>
  );
}

/**
 * What a page says when the API would not answer.
 *
 * Never an empty table. "No deliveries" and "the backend is unreachable" look
 * identical in a list, and the second one is the only one worth waking
 * somebody up for.
 */
export function LoadFailure({ what, detail }: { what: string; detail: string }) {
  return (
    <ErrorPanel title={`Could not load ${what}.`} detail={detail} />
  );
}
