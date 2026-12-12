import Link from "next/link";

import { getT } from "@/lib/i18n/server";

/**
 * Previous / next for a list the API pages (audits NF-136, AP-12).
 *
 * Lists used to stop at the first 50 rows with no way past them. The other
 * filters in the address bar are kept, so paging never drops a search.
 */
export async function Pager({
  path,
  params,
  page,
  perPage,
  total,
  shown,
  param = "page",
  anchor,
}: {
  path: string;
  params: Record<string, string | undefined>;
  page: number;
  perPage: number;
  total: number | null;
  shown: number;
  /** The address-bar name of the page number, for a page with two lists. */
  param?: string;
  /** The tab to reopen after paging (record pages with tabs). */
  anchor?: string;
}) {
  const t = await getT();
  const last = total === null ? null : Math.max(1, Math.ceil(total / perPage));
  const hasNext = last === null ? shown >= perPage : page < last;

  if (page <= 1 && !hasNext) return null;

  const href = (target: number) => {
    const query = new URLSearchParams();
    for (const [key, value] of Object.entries(params)) {
      if (value) query.set(key, value);
    }
    query.set(param, String(target));
    return `${path}?${query}${anchor ? `#${anchor}` : ""}`;
  };

  const button = "inline-flex min-h-9 items-center rounded-lg border border-line-strong bg-surface px-3 text-sm font-medium text-ink hover:bg-muted";
  const off = "inline-flex min-h-9 items-center rounded-lg border border-line px-3 text-sm text-black/35";
  const from = (page - 1) * perPage + 1;
  const to = (page - 1) * perPage + shown;

  return (
    <nav className="flex flex-wrap items-center justify-between gap-3 border-t border-line pt-3 text-sm" aria-label={t("pager.label")}>
      <span className="text-black/60 tabular-nums">
        {total === null || shown === 0 ? (last === null ? t("pager.page", { page }) : t("pager.pageOf", { page, last })) : t("pager.showing", { from, to, total })}
      </span>
      <span className="flex items-center gap-2">
        {page > 1 ? (
          <Link href={href(page - 1)} className={button} rel="prev">
            {t("pager.previous")}
          </Link>
        ) : (
          <span className={off} aria-disabled="true">
            {t("pager.previous")}
          </span>
        )}
        {last !== null && (
          <span className="px-1 text-black/60 tabular-nums">{t("pager.pageOf", { page, last })}</span>
        )}
        {hasNext ? (
          <Link href={href(page + 1)} className={button} rel="next">
            {t("pager.next")}
          </Link>
        ) : (
          <span className={off} aria-disabled="true">
            {t("pager.next")}
          </span>
        )}
      </span>
    </nav>
  );
}

/** A page number from the address bar, never below 1. */
export function pageParam(value: string | undefined): number {
  const n = Number.parseInt(value ?? "1", 10);
  return Number.isFinite(n) && n > 0 ? Math.min(n, 10_000) : 1;
}
