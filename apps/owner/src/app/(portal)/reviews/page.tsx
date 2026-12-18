import Link from "next/link";

import { ApiError, apiPage } from "@/lib/api";
import { shortDate } from "@/lib/format";
import { Empty, ErrorPanel, PageHeader, Pill, ReadOnlyNotice } from "@/components/ui";
import { ReviewActions } from "@/components/reviews";
import { myPermissions, ownedRestaurants, selectedBranch } from "@/lib/session";
import type { Review, ReviewsMeta } from "@/lib/portal-types";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";

export const dynamic = "force-dynamic";

const FILTERS = ["all", "unanswered", "with_comment", "reported"] as const;
type Filter = (typeof FILTERS)[number];

function stars(score: number): string {
  return "★".repeat(score) + "☆".repeat(Math.max(0, 5 - score));
}

/**
 * Customers' reviews for the branch (restaurant portal, "Reviews"): read
 * them, answer in public (the answer is checked: no phone numbers, emails or
 * links) and report an abusive one to TastyLife, who decides.
 */
export default async function ReviewsPage({
  searchParams,
}: {
  searchParams: Promise<{ filter?: string; score?: string; page?: string }>;
}) {
  const params = await searchParams;
  const filter: Filter = FILTERS.includes(params.filter as Filter) ? (params.filter as Filter) : "all";
  const score = params.score && /^[1-5]$/.test(params.score) ? params.score : undefined;
  const page = params.page && /^\d{1,4}$/.test(params.page) ? Number(params.page) : 1;
  const t = await getT();
  const locale = await getLocale();
  const restaurants = await ownedRestaurants();
  const branch = await selectedBranch(restaurants);
  const permissions = await myPermissions();
  const canAnswer = !branch.isAll && (permissions === null || permissions.includes("owner.menu.manage"));

  let reviews: Review[];
  let meta: ReviewsMeta;
  let total: number;

  try {
    const query = new URLSearchParams({ filter, page: String(page) });
    if (score) query.set("score", score);
    const answer = await apiPage<Review>(`/owner/branches/${branch.id}/reviews?${query}`);
    reviews = answer.items;
    meta = answer.meta as unknown as ReviewsMeta;
    total = answer.total ?? reviews.length;
  } catch (error) {
    return <ErrorPanel title={t("reviews.loadFailed")} detail={error instanceof ApiError ? error.message : t("common.unknownError")} />;
  }

  const link = (changes: Record<string, string | undefined>) => {
    const next = new URLSearchParams();
    const merged = { filter, score, ...changes };
    for (const [key, value] of Object.entries(merged)) if (value && !(key === "filter" && value === "all")) next.set(key, value);
    return `/reviews${next.size > 0 ? `?${next}` : ""}`;
  };
  const lastPage = Math.max(1, Math.ceil(total / 25));
  const summary = meta.summary;
  const maxCount = Math.max(1, ...Object.values(summary.by_score ?? {}));

  return (
    <>
      <PageHeader title={t("nav.reviews")} detail={t("reviews.publicNote")} />
      {branch.isAll && <ReadOnlyNotice text={t("common.readOnlyNotice")} />}

      <div className="grid items-start gap-5 lg:grid-cols-[20rem_minmax(0,1fr)] [&>*]:min-w-0">
        <section aria-label={t("reviews.summary")} className="rounded-[1.25rem] border border-line bg-surface p-6 lg:sticky lg:top-[calc(var(--tl-topbar-height)+1.5rem)]">
          <p className="tl-display tl-num text-[3rem] font-semibold leading-none text-ink">
            {summary.average === null ? "—" : summary.average.toFixed(1)}
            {summary.average !== null && <span className="text-[1.5rem] text-brand"> ★</span>}
          </p>
          <p className="mt-2 text-lg tracking-[0.15em] text-brand" aria-hidden="true">
            {stars(Math.round(summary.average ?? 0))}
          </p>
          <p className="mt-1 text-sm text-ink-muted">{t("reviews.count", { count: summary.count })}</p>
          <ol className="mt-5 space-y-1.5">
            {[5, 4, 3, 2, 1].map((s) => {
              const n = summary.by_score?.[String(s)] ?? 0;
              const share = summary.count > 0 ? Math.round((n / summary.count) * 100) : 0;
              return (
                <li key={s}>
                  <Link
                    href={link({ score: score === String(s) ? undefined : String(s), page: undefined })}
                    aria-current={score === String(s) ? "true" : undefined}
                    className="flex min-h-7 items-center gap-3 rounded-sm text-sm hover:text-ink"
                  >
                    <span className="w-4 tabular-nums text-ink-muted">{s}</span>
                    <span className="h-2 flex-1 rounded-full bg-muted">
                      <span className={`block h-2 rounded-full ${score === String(s) ? "bg-ink" : "bg-brand"}`} style={{ width: `${(n / maxCount) * 100}%` }} />
                    </span>
                    <span className="w-10 text-right tabular-nums text-ink-muted">{share}%</span>
                  </Link>
                </li>
              );
            })}
          </ol>
          <p className="mt-5 flex items-center justify-between border-t border-line pt-4 text-sm">
            <span className="text-ink-muted">{t("reviews.unanswered")}</span>
            <span className={`tl-num rounded-full px-2.5 py-0.5 text-xs font-semibold ${summary.unanswered > 0 ? "bg-warning-soft text-warning" : "bg-muted text-ink-muted"}`}>
              {summary.unanswered}
            </span>
          </p>
        </section>

        <div className="min-w-0 space-y-4">
          <nav className="flex flex-wrap gap-2" aria-label={t("reviews.filters")}>
            {FILTERS.map((f) => (
              <Link
                key={f}
                href={link({ filter: f, page: undefined })}
                aria-current={filter === f ? "page" : undefined}
                className={`inline-flex min-h-9 items-center gap-1.5 rounded-full border px-3.5 text-sm font-semibold ${filter === f ? "border-ink bg-ink text-surface" : "border-line-strong bg-surface text-ink hover:bg-muted"}`}
              >
                {t(`reviews.filter.${f}` as MessageKey)}
                {f === "unanswered" && summary.unanswered > 0 && <span className="tl-num opacity-80">{summary.unanswered}</span>}
              </Link>
            ))}
            {score && (
              <Link href={link({ score: undefined, page: undefined })} className="inline-flex min-h-9 items-center rounded-full border border-line-strong bg-surface px-3.5 text-sm hover:bg-muted">
                {t("reviews.clearScore", { score })}
              </Link>
            )}
          </nav>

          {reviews.length === 0 ? (
            <Empty title={t("reviews.none")} />
          ) : (
            <ul className="space-y-3">
              {reviews.map((review) => (
                <li key={review.id} className="space-y-3 rounded-[1.125rem] border border-line bg-surface p-5">
                  <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <span aria-hidden="true" className="inline-flex h-9 w-9 items-center justify-center rounded-full bg-brand-soft text-xs font-bold text-brand-text">
                      {review.score}★
                    </span>
                    <span className="min-w-0 flex-1">
                      <span className="block text-sm font-semibold text-ink">{review.order_reference ?? t("today.aCustomer")}</span>
                      {branch.isAll && review.branch && <span className="block text-xs text-ink-subtle">{review.branch}</span>}
                    </span>
                    {review.reported && <Pill tone="warn">{t("reviews.reportedPill")}</Pill>}
                    <span className={review.score <= 2 ? "text-danger" : "text-brand"} aria-label={t("reviews.stars", { count: review.score })}>
                      {stars(review.score)}
                    </span>
                    <span className="text-xs text-ink-subtle">{shortDate(review.created_at, locale)}</span>
                  </div>
                  {review.comment ? <p className="text-[0.9375rem] text-ink">{review.comment}</p> : <p className="text-sm text-ink-subtle">{t("reviews.noComment")}</p>}
                  {review.reply && (
                    <div className="rounded-xl bg-muted px-4 py-3 text-sm">
                      <span className="font-semibold text-ink">{t("reviews.yourReply")}:</span> {review.reply}
                    </div>
                  )}
                  {canAnswer && <ReviewActions branchId={branch.id} review={review} maxLength={meta.reply_max_length ?? 600} />}
                </li>
              ))}
            </ul>
          )}
        </div>
      </div>

      {lastPage > 1 && (
        <nav className="flex items-center justify-between text-sm" aria-label={t("reviews.pages")}>
          {page > 1 ? <Link href={link({ page: String(page - 1) })} className="underline">{t("reviews.previous")}</Link> : <span />}
          <span className="text-ink-muted">{t("reviews.pageOf", { page, last: lastPage })}</span>
          {page < lastPage ? <Link href={link({ page: String(page + 1) })} className="underline">{t("reviews.next")}</Link> : <span />}
        </nav>
      )}
    </>
  );
}
