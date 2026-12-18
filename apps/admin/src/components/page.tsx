import Link from "next/link";

import { getT } from "@/lib/i18n/server";

/**
 * The parts every console page is built from (admin design close-out), so a
 * page reads the same wherever it is: where you are and what the page is for
 * at the top, then the filters, then the list or the record.
 *
 *  - PageHeader: breadcrumbs, the title, one plain sentence saying what the
 *    page is for, badges next to the title, and the page's actions (the main
 *    one in orange, on the right).
 *  - FilterBar / FilterField: the filters of a list, in one row, sent in the
 *    address bar like before (bookmarkable; nothing needs JavaScript).
 *  - SummaryCard: the head of a record page - its key facts in a grid.
 *
 * Tables, empty, loading and error states are in ui.tsx; tabs for record
 * pages in tabs.tsx.
 */

export type Crumb = { label: string; href?: string };

export async function PageHeader({
  title,
  description,
  breadcrumbs,
  actions,
  badges,
}: {
  title: React.ReactNode;
  description?: React.ReactNode;
  /** The pages above this one; this page itself is added at the end. */
  breadcrumbs?: Crumb[];
  actions?: React.ReactNode;
  /** Status badges shown next to the title. */
  badges?: React.ReactNode;
}) {
  const t = await getT();

  return (
    <header className="space-y-2" data-page-header="">
      {breadcrumbs && breadcrumbs.length > 0 && (
        <nav aria-label={t("page.breadcrumbs")}>
          <ol className="flex flex-wrap items-center gap-1 text-xs text-black/60">
            {breadcrumbs.map((crumb) => (
              <li key={crumb.label} className="flex items-center gap-1">
                {crumb.href ? (
                  <Link href={crumb.href} className="rounded hover:text-ink hover:underline">
                    {crumb.label}
                  </Link>
                ) : (
                  <span>{crumb.label}</span>
                )}
                <span aria-hidden="true" className="text-black/35">
                  /
                </span>
              </li>
            ))}
            <li aria-current="page" className="max-w-[40ch] truncate font-medium text-black/75">
              {title}
            </li>
          </ol>
        </nav>
      )}
      <div className="flex flex-wrap items-start justify-between gap-x-6 gap-y-3">
        <div className="min-w-[min(100%,22rem)] flex-1">
          <div className="flex flex-wrap items-center gap-2">
            <h1 className="text-[28px] font-semibold leading-tight tracking-[-0.025em] text-ink">{title}</h1>
            {badges}
          </div>
          {description && <div className="mt-1.5 max-w-3xl text-sm text-black/60">{description}</div>}
        </div>
        {actions && <div className="flex max-w-full flex-wrap items-center gap-2">{actions}</div>}
      </div>
    </header>
  );
}

/**
 * A row of filters for a list. A plain GET form: the choice stays in the
 * address bar, so a filtered list can be bookmarked or sent to a colleague.
 * "Clear" goes back to the page with no filters.
 */
export async function FilterBar({
  action,
  children,
  clearHref,
  active = false,
  submitLabel,
}: {
  /** The page's own path. */
  action: string;
  children: React.ReactNode;
  /** Where "Clear" goes; the page's path when left out. */
  clearHref?: string;
  /** Whether any filter is set (shows "Clear"). */
  active?: boolean;
  submitLabel?: string;
}) {
  const t = await getT();

  return (
    <form
      method="get"
      action={action}
      role="search"
      aria-label={t("page.filters")}
      className="flex flex-wrap items-end gap-3"
    >
      {children}
      <div className="ml-auto flex items-center gap-2">
        {active && (
          <Link href={clearHref ?? action} className="rounded-lg px-3 py-2 text-sm font-medium text-black/60 hover:bg-muted hover:text-ink">
            {t("page.clearFilters")}
          </Link>
        )}
        <button type="submit" className="rounded-lg border border-line-strong bg-surface px-3 py-2 text-sm font-semibold text-ink hover:bg-muted">
          {submitLabel ?? t("page.applyFilters")}
        </button>
      </div>
    </form>
  );
}

/** One labelled control inside a FilterBar. */
export function FilterField({ label, children, grow = false }: { label: string; children: React.ReactNode; grow?: boolean }) {
  return (
    <label className={`flex flex-col gap-1 text-xs font-medium text-black/60 ${grow ? "min-w-48 flex-1" : ""}`}>
      <span>{label}</span>
      {children}
    </label>
  );
}

/** The class every input and select in a filter bar uses. */
export const filterControl = "min-h-9 rounded-lg border px-2.5 py-1.5 text-sm font-normal text-ink";

/**
 * The head of a record page: its key facts in a grid of label and value.
 * Values may be anything (a badge, a link); an empty value shows a dash.
 */
export function SummaryCard({
  items,
  children,
  footer,
}: {
  items: { label: string; value: React.ReactNode; hint?: React.ReactNode }[];
  /** Shown above the facts, e.g. a picture or a notice. */
  children?: React.ReactNode;
  footer?: React.ReactNode;
}) {
  return (
    <section className="rounded-2xl border border-line bg-surface p-4 shadow-sm sm:p-6" data-summary-card="">
      {children}
      <dl className={`grid gap-x-6 gap-y-4 sm:grid-cols-2 lg:grid-cols-4 ${children ? "mt-4" : ""}`}>
        {items.map((item) => (
          <div key={item.label} className="min-w-0">
            <dt className="text-xs font-medium text-black/60">{item.label}</dt>
            <dd className="mt-1 break-words text-sm font-medium text-ink">
              {item.value === null || item.value === undefined || item.value === "" ? <span className="text-black/40">—</span> : item.value}
            </dd>
            {item.hint && <dd className="mt-0.5 text-xs text-black/60">{item.hint}</dd>}
          </div>
        ))}
      </dl>
      {footer && <div className="mt-4 border-t border-line pt-4">{footer}</div>}
    </section>
  );
}

/**
 * A button-styled link for page actions. `plain` makes it an ordinary link
 * (a download or a file), which the browser must open itself.
 */
export function ActionLink({ href, children, primary = false, plain = false }: { href: string; children: React.ReactNode; primary?: boolean; plain?: boolean }) {
  const className = primary
    ? "inline-flex min-h-9 items-center rounded-lg bg-primary px-3 py-2 text-sm font-semibold text-on-primary shadow-sm"
    : "inline-flex min-h-9 items-center rounded-lg border border-line-strong bg-surface px-3 py-2 text-sm font-medium text-ink hover:bg-muted";

  return plain ? (
    <a href={href} className={className}>
      {children}
    </a>
  ) : (
    <Link href={href} className={className}>
      {children}
    </Link>
  );
}

/**
 * Quick filters shown as a row of chips (Waiting / Approved / Rejected).
 * Links, so each view has its own address.
 */
export function ViewTabs({ items, label }: { items: { href: string; label: string; current: boolean; count?: number }[]; label: string }) {
  return (
    <nav aria-label={label} className="flex flex-wrap gap-2 text-[13px]">
      {items.map((item) => (
        <Link
          key={item.href}
          href={item.href}
          aria-current={item.current ? "page" : undefined}
          className={`inline-flex min-h-8 items-center gap-1.5 rounded-full border px-3.5 font-semibold ${
            item.current ? "border-ink bg-ink text-surface" : "border-line-strong bg-surface text-ink hover:bg-muted"
          }`}
        >
          {item.label}
          {item.count !== undefined && <span className={`tabular-nums ${item.current ? "opacity-75" : "text-black/55"}`}>{item.count}</span>}
        </Link>
      ))}
    </nav>
  );
}

/**
 * A page action that opens a small panel under its button, e.g. the
 * download form of a list: its dates and options stay out of the way until
 * asked for. A plain <details>, so it works without JavaScript.
 */
export function ActionPanel({ label, children, primary = false, title }: { label: string; children: React.ReactNode; primary?: boolean; title?: string }) {
  return (
    <details className="group relative">
      <summary
        className={`inline-flex min-h-9 cursor-pointer list-none items-center gap-1.5 rounded-lg px-3 py-2 text-sm [&::-webkit-details-marker]:hidden ${
          primary ? "bg-primary font-semibold text-on-primary shadow-sm" : "border border-line-strong bg-surface font-medium text-ink hover:bg-muted"
        }`}
      >
        {label}
        <svg aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" strokeWidth="2" className="transition-transform group-open:rotate-180">
          <path d="M6 9l6 6 6-6" />
        </svg>
      </summary>
      <div className="z-30 mt-2 max-h-[80vh] max-sm:fixed max-sm:inset-x-3 max-sm:top-24 sm:absolute sm:right-0 sm:w-[min(40rem,90vw)] overflow-y-auto rounded-2xl border border-line bg-surface p-5 text-left shadow-xl">
        {title && <h2 className="mb-3 text-base font-semibold text-ink">{title}</h2>}
        {children}
      </div>
    </details>
  );
}
