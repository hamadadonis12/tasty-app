import { DecisionForm } from "@/components/decision-form";
import { LoadFailure } from "@/components/load-failure";
import { PageHeader } from "@/components/page";
import { Pager, pageParam } from "@/components/pager";
import { Card, Empty, Pill } from "@/components/ui";
import { ApiError, apiPage, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import type { MessageKey } from "@/lib/i18n/translate";
import type { Rating } from "@/lib/operations-types";
import { decideReportedReview } from "@/lib/review-actions";

export const dynamic = "force-dynamic";

/** A reported review, as GET /admin/ratings?reported=1 sends it. */
export type ReportedReview = Rating & {
  reply: string | null;
  reported_at: string | null;
  report_reason: string | null;
  report_note: string | null;
};

const CODES = ["abusive", "personal_information", "not_about_order", "spam", "other"] as const;

/**
 * Reported reviews (admin design close-out): reviews a restaurant reported
 * as abusive from its portal, oldest report first. Hiding one takes it off
 * the restaurant's page and out of its average, with a reason code; keeping
 * it leaves it published. Either way it leaves this queue, and the decision
 * is in the audit log.
 */
export default async function ReportedReviewsPage({ searchParams }: { searchParams: Promise<{ page?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const page = pageParam((await searchParams).page);

  let reviews: Awaited<ReturnType<typeof apiPage<ReportedReview>>>;
  try {
    reviews = await apiPage<ReportedReview>(`/admin/ratings?reported=1&page=${page}`);
  } catch (error) {
    return (
      <>
        <PageHeader title={t("reviews.title")} />
        <LoadFailure what={t("reviews.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />
      </>
    );
  }

  return (
    <>
      <PageHeader
        title={t("reviews.title")}
        description={t("reviews.description")}
        badges={reviews.total ? <Pill tone="warn">{t("reviews.waiting", { count: reviews.total })}</Pill> : undefined}
      />

      {reviews.items.length === 0 ? (
        <Card>
          <Empty title={t("reviews.none")} detail={t("reviews.noneDetail")} />
        </Card>
      ) : (
        <ul className="space-y-4" aria-label={t("reviews.title")}>
          {reviews.items.map((review) => (
            <li key={review.id}>
              <Card>
                <div className="flex flex-wrap items-start justify-between gap-3">
                  <div className="min-w-0">
                    <p className="font-semibold">
                      {review.restaurant}
                      <span className="ml-2 text-sm font-normal text-black/60">
                        {review.order_reference} · {shortDateTime(review.created_at, locale)}
                      </span>
                    </p>
                    {/* The restaurant's own stars, named, with the driver's apart (QA D9). */}
                    <p className="mt-1 text-sm" aria-label={t("reviews.score", { score: review.restaurant_score })} data-testid="restaurant-stars">
                      <span className="mr-1 text-black/65">{t("reviews.forRestaurant")}</span>
                      <span aria-hidden="true" className="text-amber-500">
                        {"★".repeat(review.restaurant_score)}
                      </span>
                      <span aria-hidden="true" className="text-black/20">
                        {"★".repeat(Math.max(0, 5 - review.restaurant_score))}
                      </span>
                    </p>
                    {review.driver_score !== null && (
                      <p className="text-xs text-black/60" data-testid="driver-stars">
                        {t("reviews.driverScore", { score: review.driver_score })}
                      </p>
                    )}
                  </div>
                  <Pill tone="warn">
                    {t("reviews.reportedOn", { when: shortDateTime(review.reported_at, locale) })}
                  </Pill>
                </div>

                {review.comment && <blockquote className="mt-3 border-l-4 border-line-strong pl-3 text-sm">{review.comment}</blockquote>}
                {review.reply && (
                  <p className="mt-2 text-sm text-black/60">
                    <span className="font-medium">{t("reviews.reply")}</span> {review.reply}
                  </p>
                )}

                <div className="mt-3 rounded-lg bg-amber-50 px-3 py-2 text-sm text-amber-900">
                  <span className="font-medium">{t("reviews.why")}</span>{" "}
                  {review.report_reason ? t(`ops.moderation.${review.report_reason}` as MessageKey) : "—"}
                  {review.report_note && <> · “{review.report_note}”</>}
                </div>

                <div className="mt-4 flex flex-wrap items-end gap-4 border-t border-line pt-4">
                  <DecisionForm action={decideReportedReview} label={t("reviews.hide")} danger confirm className="flex flex-wrap items-end gap-2">
                    <input type="hidden" name="rating" value={review.id} />
                    <input type="hidden" name="decision" value="hide" />
                    <label className="flex flex-col gap-1 text-xs text-black/60">
                      {t("ops.moderation")}
                      <select
                        name="moderation_code"
                        required
                        defaultValue={CODES.includes(review.report_reason as (typeof CODES)[number]) ? (review.report_reason as string) : "abusive"}
                        className="min-h-9 rounded-lg border px-2 text-sm text-ink"
                      >
                        {CODES.map((code) => (
                          <option key={code} value={code}>
                            {t(`ops.moderation.${code}`)}
                          </option>
                        ))}
                      </select>
                    </label>
                  </DecisionForm>
                  <DecisionForm action={decideReportedReview} label={t("reviews.keep")} className="flex items-end">
                    <input type="hidden" name="rating" value={review.id} />
                    <input type="hidden" name="decision" value="keep" />
                  </DecisionForm>
                  <p className="basis-full text-xs text-black/60">{t("reviews.decisionHint")}</p>
                </div>
              </Card>
            </li>
          ))}
        </ul>
      )}
      <Pager path="/reviews" params={{}} page={page} perPage={reviews.perPage} total={reviews.total} shown={reviews.items.length} />
    </>
  );
}
