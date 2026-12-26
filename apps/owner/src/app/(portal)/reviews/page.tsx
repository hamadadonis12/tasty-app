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

  const filterOrder: Filter[] = ["unanswered", "all", "with_comment", "reported"];
  const initials = (name: string | null | undefined) =>
    (name ?? "")
      .split(/\s+/)
      .filter(Boolean)
      .slice(0, 2)
      .map((part) => part[0]?.toUpperCase())
      .join("") || "★";

  return (
    <>
      <PageHeader title={t("nav.reviews")} />
      {branch.isAll && <ReadOnlyNotice text={t("common.readOnlyNotice")} />}

      <div className="grid items-start gap-4 lg:grid-cols-[18.75rem_minmax(0,1fr)] [&>*]:min-w-0">
        <div className="space-y-4 lg:sticky lg:top-[calc(var(--tl-topbar-height)+1.5rem)]">
          <section aria-label={t("reviews.summary")} className="rounded-panel border bg-surface p-5">
            <p className="tl-num flex items-baseline gap-1 text-[3rem] font-extrabold leading-none text-ink">
              {summary.average === null ? "—" : summary.average.toFixed(1)}
              {summary.average !== null && <span className="text-2xl text-[#E5A32A]">★</span>}
            </p>
            <p className="mt-1.5 text-sm text-ink-muted">{t("reviews.count", { count: summary.count })}</p>
            <ol className="mt-4 space-y-1">
              {[5, 4, 3, 2, 1].map((s) => {
                const n = summary.by_score?.[String(s)] ?? 0;
                return (
                  <li key={s}>
                    <Link
                      href={link({ score: score === String(s) ? undefined : String(s), page: undefined })}
                      aria-current={score === String(s) ? "true" : undefined}
                      aria-label={t("reviews.showScore", { score: s, count: n })}
                      className="flex min-h-6 items-center gap-3 rounded-sm text-sm hover:text-ink"
                    >
                      <span className="w-3 tabular-nums text-ink">{s}</span>
                      <span className="h-1.5 flex-1 rounded-full bg-muted">
                        <span className={`block h-1.5 rounded-full ${score === String(s) ? "bg-ink" : "bg-[#E5A32A]"}`} style={{ width: `${(n / maxCount) * 100}%` }} />
                      </span>
                      <span className="w-9 text-right tabular-nums text-ink">{n}</span>
                    </Link>
                  </li>
                );
              })}
            </ol>
          </section>

          <nav aria-label={t("reviews.filters")} className="rounded-panel border bg-surface p-3">
            <ul className="space-y-0.5">
              {filterOrder.map((f) => (
                <li key={f}>
                  <Link
                    href={link({ filter: f, page: undefined })}
                    aria-current={filter === f ? "page" : undefined}
                    className={`flex min-h-10 items-center justify-between rounded-xl px-3 text-sm ${filter === f ? "bg-muted font-extrabold text-ink" : "font-medium text-ink hover:bg-muted/60"}`}
                  >
                    {t(`reviews.side.${f}` as MessageKey)}
                    {f === "unanswered" && summary.unanswered > 0 && (
                      <span className="tl-num rounded-full bg-brand px-2 text-xs font-bold text-[#141414]">{summary.unanswered}</span>
                    )}
                  </Link>
                </li>
              ))}
            </ul>
            {score && (
              <Link href={link({ score: undefined, page: undefined })} className="mt-2 flex min-h-9 items-center rounded-xl px-3 text-sm text-ink-muted underline-offset-2 hover:underline">
                {t("reviews.clearScore", { score })}
              </Link>
            )}
          </nav>
        </div>

        <div className="min-w-0">
          {reviews.length === 0 ? (
            <Empty title={t("reviews.none")} />
          ) : (
            <ul className="space-y-3">
              {[...reviews]
                // Waiting for an answer first; otherwise newest first, as the API sends them.
                .sort((a, b) => Number(Boolean(b.comment) && !b.reply) - Number(Boolean(a.comment) && !a.reply))
                .map((review) => {
                const waiting = Boolean(review.comment) && !review.reply && canAnswer;
                return (
                  <li
                    key={review.id}
                    className={`space-y-3 rounded-panel border bg-surface p-5 ${waiting ? "outline outline-2 -outline-offset-1 outline-brand" : ""}`}
                  >
                    <div className="flex items-start gap-3">
                      <span
                        aria-hidden="true"
                        className={`inline-flex h-10 w-10 shrink-0 items-center justify-center rounded-full text-sm font-extrabold ${
                          review.score >= 4 ? "bg-success-soft text-success" : review.score <= 2 ? "bg-brand-soft text-brand-text" : "bg-muted text-ink"
                        }`}
                      >
                        {initials(review.customer)}
                      </span>
                      <span className="min-w-0 flex-1">
                        <span className="block font-extrabold text-ink">{review.customer ?? t("today.aCustomer")}</span>
                        <span className="block text-xs text-ink-muted">
                          {[
                            review.comment ? review.order_reference : t("reviews.starsOnly"),
                            shortDate(review.created_at, locale),
                            review.branch,
                          ]
                            .filter(Boolean)
                            .join(" · ")}
                        </span>
                      </span>
                      {review.reported && <Pill tone="warn">{t("reviews.reportedPill")}</Pill>}
                      <span className="shrink-0 tracking-[0.12em]" aria-label={t("reviews.stars", { count: review.score })}>
                        <span className="text-[#E5A32A]">{"★".repeat(review.score)}</span>
                        <span className="text-line-strong">{"★".repeat(Math.max(0, 5 - review.score))}</span>
                      </span>
                    </div>
                    {review.comment && <p className="text-[0.9375rem] text-ink">{review.comment}</p>}
                    {review.reply && (
                      <div className="rounded-xl bg-muted px-4 py-3 text-sm">
                        <span className="font-bold text-ink">{t("reviews.yourReply")}:</span> {review.reply}
                      </div>
                    )}
                    {canAnswer && (review.comment || review.reply || !review.reported) && (
                      <ReviewActions branchId={branch.id} review={review} maxLength={meta.reply_max_length ?? 600} />
                    )}
                  </li>
                );
              })}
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
