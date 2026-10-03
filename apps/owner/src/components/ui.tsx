/**
 * The portal's small vocabulary of surfaces.
 *
 * Kept deliberately plain. A restaurant portal is read in a kitchen, often on
 * a propped-up tablet with flour on the screen, so the things that matter are
 * contrast and target size rather than decoration.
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
 * Shown wherever "All branches" removes an action.
 *
 * The combined view is a read: an edit made there would have to pick a branch
 * on the customer's behalf, and the one it picked would be invisible.
 */
export function ReadOnlyNotice() {
  return (
    <div className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">
      You are looking at all branches together. Choose a single branch to make changes.
    </div>
  );
}
