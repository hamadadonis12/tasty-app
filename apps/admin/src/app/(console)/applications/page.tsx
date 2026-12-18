import Link from "next/link";

import { DecisionForm } from "@/components/decision-form";
import { Card, Empty, Pill, Who, StatStrip } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ApiError, apiPage, shortDateTime, countText, countsOf } from "@/lib/api";
import { decideApplication } from "@/lib/decision-actions";
import type { RestaurantApplication } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";
import { PageHeader, ViewTabs } from "@/components/page";

export const dynamic = "force-dynamic";

/**
 * Restaurant applications (audit G-120).
 *
 * A restaurant applies on the public form. Approving creates the restaurant
 * (not yet live) and invites its owner, who then completes the setup
 * checklist in the restaurant portal; the restaurant page shows how far they
 * got, and switching it on is refused until they finish.
 */
export default async function ApplicationsPage({ searchParams }: { searchParams: Promise<{ status?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const { status = "submitted" } = await searchParams;

  let applications: Awaited<ReturnType<typeof apiPage<RestaurantApplication>>>;

  try {
    applications = await apiPage<RestaurantApplication>(`/admin/restaurant-applications?status=${encodeURIComponent(status)}`);
  } catch (error) {
    return <LoadFailure what={t("applications.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const counts = await countsOf("/admin/restaurant-applications", "status", ["submitted", "approved", "rejected"] as const);

  return (
    <>
      <PageHeader title={t("applications.title")} description={t("desc.applications")} />
      <StatStrip
        label={t("page.figures")}
        items={[
          { label: t("applications.status.submitted"), value: countText(counts["submitted"]), href: undefined, tone: "warn" as const },
          { label: t("applications.status.approved"), value: countText(counts["approved"]), href: undefined, tone: "good" as const },
          { label: t("applications.status.rejected"), value: countText(counts["rejected"]), href: undefined },
        ]}
      />

      <ViewTabs
        label={t("page.filters")}
        items={(["submitted", "approved", "rejected"] as const).map((s) => ({ href: `/applications?status=${s}`, label: t(`applications.status.${s}`), current: s === status }))}
      />

      <Card title={t("applications.title")}>
        {applications.items.length === 0 ? (
          <Empty title={t("applications.none")} />
        ) : (
          <ul className="space-y-4">
            {applications.items.map((application) => (
              <li key={application.id} className="space-y-2 border-b border-black/10 pb-4 text-sm">
                <div className="flex flex-wrap items-center gap-2">
                  <Who name={application.restaurant_name} size={30} />
                  {application.cuisine && <Pill tone="info">{application.cuisine}</Pill>}
                  <span className="text-black/65">{shortDateTime(application.submitted_at, locale)}</span>
                </div>
                <p>
                  {application.contact_name} · {application.email} · {application.phone}
                </p>
                <p className="text-black/70">
                  {application.address}, {application.city} · {t("applications.branches", { count: application.branch_count })}
                </p>
                {application.message && <p className="italic text-black/70">“{application.message}”</p>}

                {/* Sent again from the same email while this was open (finding 8). */}
                {(application.resubmissions ?? []).length > 0 && (
                  <details className="rounded-lg border border-amber-200 bg-amber-50 p-2 text-amber-900">
                    <summary className="cursor-pointer font-medium">
                      {t("applications.sentAgain", { count: application.resubmissions!.length, when: shortDateTime(application.resubmitted_at ?? null, locale) })}
                    </summary>
                    <ul className="mt-2 space-y-2">
                      {application.resubmissions!.map((again) => (
                        <li key={again.at}>
                          <span className="font-medium">{shortDateTime(again.at, locale)}</span>: {again.restaurant_name} · {again.contact_name} · {again.phone} ·{" "}
                          {again.address}, {again.city} · {t("applications.branches", { count: again.branch_count })}
                          {again.message && <span className="block italic">“{again.message}”</span>}
                        </li>
                      ))}
                    </ul>
                  </details>
                )}

                {application.status === "submitted" && <p className="text-black/65">{t("applications.whatApprovalDoes")}</p>}

                {application.status === "submitted" ? (
                  <div className="flex flex-wrap gap-4">
                    <DecisionForm action={decideApplication} label={t("applications.approve")} confirm className="flex flex-wrap items-end gap-2">
                      <input type="hidden" name="application" value={application.id} />
                      <input type="hidden" name="decision" value="approve" />
                      <input name="note" placeholder={t("applications.note")} className="rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm" />
                    </DecisionForm>
                    <DecisionForm action={decideApplication} label={t("applications.reject")} confirm danger className="flex flex-wrap items-end gap-2">
                      <input type="hidden" name="application" value={application.id} />
                      <input type="hidden" name="decision" value="reject" />
                      <input
                        name="note"
                        required
                        placeholder={t("applications.reason")}
                        className="rounded-xl border border-black/15 bg-surface px-3 py-2 text-sm"
                      />
                    </DecisionForm>
                  </div>
                ) : (
                  <p className="text-black/65">
                    {t("applications.decidedBy", { who: application.decided_by ?? "—", when: shortDateTime(application.decided_at, locale) })}
                    {application.decision_reason && ` · ${application.decision_reason}`}
                  </p>
                )}

                {application.restaurant && (
                  <p>
                    <Link href={`/restaurants/${application.restaurant.id}`} className="underline">
                      {application.restaurant.name}
                    </Link>{" "}
                    ·{" "}
                    {application.restaurant.setup.ready
                      ? t("setup.readyNotAsked")
                      : t("applications.setupProgress", {
                          done: application.restaurant.setup.steps.filter((s) => s.done).length,
                          total: application.restaurant.setup.steps.length,
                        })}
                  </p>
                )}
              </li>
            ))}
          </ul>
        )}
      </Card>
    </>
  );
}
