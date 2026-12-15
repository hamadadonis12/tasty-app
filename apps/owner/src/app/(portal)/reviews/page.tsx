import Link from "next/link";

import { ApiError, apiPage } from "@/lib/api";
import { shortDate } from "@/lib/format";
import { Card, Empty, ErrorPanel, PageHeader, Pill, ReadOnlyNotice, Stat } from "@/components/ui";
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
      <PageHeader title={t("nav.reviews")} detail={branch.name} />
      {branch.isAll && <ReadOnlyNotice text={t("common.readOnlyNotice")} />}

      <section aria-label={t("reviews.summary")} className="grid gap-x-8 gap-y-4 rounded-panel border border-line bg-surface p-4 sm:grid-cols-[auto_auto_minmax(0,1fr)] sm:p-5">
        <Stat label={t("reviews.average")} value={summary.average === null ? "—" : `${summary.average.toFixed(1)} ★`} hint={t("reviews.count", { count: summary.count })} />
        <Stat label={t("reviews.unanswered")} value={String(summary.unanswered)} hint={t("reviews.unansweredHint")} />
        <ol className="space-y-1 sm:border-l sm:border-line sm:pl-8">
          {[5, 4, 3, 2, 1].map((s) => {
            const n = summary.by_score?.[String(s)] ?? 0;
            return (
              <li key={s}>
                <Link
                  href={link({ score: score === String(s) ? undefined : String(s), page: undefined })}
                  aria-current={score === String(s) ? "true" : undefined}
                  className="flex min-h-7 items-center gap-3 rounded-sm text-sm hover:text-ink"
                >
                  <span className="w-8 tabular-nums text-ink-muted">{s} ★</span>
                  <span className="h-2 flex-1 rounded-full bg-muted">
                    <span className={`block h-2 rounded-full ${score === String(s) ? "bg-ink" : "bg-brand"}`} style={{ width: `${(n / maxCount) * 100}%` }} />
                  </span>
                  <span className="w-10 text-right tabular-nums text-ink-muted">{n}</span>
                </Link>
              </li>
            );
          })}
        </ol>
      </section>

      <nav className="flex flex-wrap gap-2" aria-label={t("reviews.filters")}>
        {FILTERS.map((f) => (
          <Link
            key={f}
            href={link({ filter: f, page: undefined })}
            aria-current={filter === f ? "page" : undefined}
            className={`inline-flex min-h-10 items-center rounded-full border px-3.5 text-sm font-medium ${filter === f ? "border-ink bg-ink text-surface" : "border-line-strong bg-surface text-ink hover:bg-muted"}`}
          >
            {t(`reviews.filter.${f}` as MessageKey)}
          </Link>
        ))}
        {score && (
          <Link href={link({ score: undefined, page: undefined })} className="inline-flex min-h-10 items-center rounded-full border border-line-strong bg-surface px-3.5 text-sm hover:bg-muted">
            {t("reviews.clearScore", { score })}
          </Link>
        )}
      </nav>

      <Card>
        {reviews.length === 0 ? (
          <Empty title={t("reviews.none")} />
        ) : (
          <ul className="divide-y divide-black/10">
            {reviews.map((review) => (
              <li key={review.id} className="space-y-2 py-4 first:pt-0 last:pb-0">
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                  <span className={review.score <= 2 ? "text-danger" : "text-brand-text"} aria-label={t("reviews.stars", { count: review.score })}>
                    {stars(review.score)}
                  </span>
                  <span className="text-ink-subtle">{shortDate(review.created_at, locale)}</span>
                  {review.order_reference && <span className="text-ink-subtle">{review.order_reference}</span>}
                  {branch.isAll && review.branch && <span className="text-ink-subtle">{review.branch}</span>}
                  {review.reported && <Pill tone="warn">{t("reviews.reportedPill")}</Pill>}
                </div>
                {review.comment ? <p className="text-[0.9375rem] text-ink">{review.comment}</p> : <p className="text-sm text-ink-subtle">{t("reviews.noComment")}</p>}
                {review.reply && (
                  <div className="ml-4 border-l-2 border-line-strong pl-3 text-sm">
                    <p className="text-[0.8125rem] font-medium text-ink-subtle">{t("reviews.yourReply")}</p>
                    <p>{review.reply}</p>
                  </div>
                )}
                {canAnswer && <ReviewActions branchId={branch.id} review={review} maxLength={meta.reply_max_length ?? 600} />}
              </li>
            ))}
          </ul>
        )}
      </Card>

      {lastPage > 1 && (
        <nav className="flex items-center justify-between text-sm" aria-label={t("reviews.pages")}>
          {page > 1 ? <Link href={link({ page: String(page - 1) })} className="underline">{t("reviews.previous")}</Link> : <span />}
          <span className="text-black/65">{t("reviews.pageOf", { page, last: lastPage })}</span>
          {page < lastPage ? <Link href={link({ page: String(page + 1) })} className="underline">{t("reviews.next")}</Link> : <span />}
        </nav>
      )}
    </>
  );
}
