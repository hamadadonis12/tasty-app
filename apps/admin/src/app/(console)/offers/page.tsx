import { ActionForm } from "@/components/action-form";
import { DecisionForm } from "@/components/decision-form";
import { LoadFailure } from "@/components/load-failure";
import { ActionPanel, PageHeader, ViewTabs } from "@/components/page";
import { Pager, pageParam } from "@/components/pager";
import { Card, Empty, Pill, Table, StatStrip } from "@/components/ui";
import { ApiError, api, apiPage, countText, countsOf } from "@/lib/api";
import { shortDate } from "@/lib/format";
import { getLocale, getT } from "@/lib/i18n/server";
import { reviewOffer, setOfferApproval } from "@/lib/review-actions";

export const dynamic = "force-dynamic";

/** One restaurant offer as GET /admin/offers sends it (RestaurantOfferPresenter). */
export type RestaurantOffer = {
  id: string;
  name: string;
  restaurant: { id: string | null; name: string | null };
  branch: { id: string; name: string } | null;
  state: string | null;
  state_label: string | null;
  review_status: "pending" | "approved" | "rejected" | null;
  review_note: string | null;
  live_now: boolean;
  starts_at: string | null;
  ends_at: string | null;
  uses_count: number;
  customer_text: { headline: string; conditions: string[] };
  created_at: string | null;
};

const VIEWS = ["pending", "approved", "rejected", "all"] as const;
const TONE = { pending: "warn", approved: "good", rejected: "bad" } as const;

/**
 * Restaurant offers (admin design close-out): the offers restaurants make
 * themselves in their portal, waiting ones first, with approve and reject;
 * and the switch that decides whether new offers wait for approval at all.
 * The offer text is exactly what customers would read.
 */
export default async function OffersPage({ searchParams }: { searchParams: Promise<{ review?: string; page?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const params = await searchParams;
  const view = VIEWS.includes(params.review as (typeof VIEWS)[number]) ? (params.review as (typeof VIEWS)[number]) : "pending";
  const page = pageParam(params.page);

  let offers: Awaited<ReturnType<typeof apiPage<RestaurantOffer>>>;
  let settings: { require_approval: boolean };
  try {
    const query = new URLSearchParams({ page: String(page) });
    if (view !== "all") query.set("review", view);
    [offers, settings] = await Promise.all([
      apiPage<RestaurantOffer>(`/admin/offers?${query}`),
      api<{ require_approval: boolean }>("/admin/offers/settings"),
    ]);
  } catch (error) {
    return (
      <>
        <PageHeader title={t("offers.title")} />
        <LoadFailure what={t("offers.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />
      </>
    );
  }

  const counts = await countsOf("/admin/offers", "review", VIEWS.filter((v) => v !== "all"));

  return (
    <>
      <PageHeader
        title={t("offers.title")}
        description={t("offers.description")}
        badges={settings.require_approval ? <Pill tone="info">{t("offers.approvalOn")}</Pill> : <Pill tone="warn">{t("offers.approvalOff")}</Pill>}
        actions={
          <ActionPanel primary={!settings.require_approval} label={t("offers.settingTitle")} title={t("offers.settingTitle")}>
            <p className="mb-3 text-sm text-black/60">{settings.require_approval ? t("offers.settingOnHint") : t("offers.settingOffHint")}</p>
            <ActionForm
              action={setOfferApproval}
              submitLabel={settings.require_approval ? t("offers.turnOff") : t("offers.turnOn")}
              tone={settings.require_approval ? "quiet" : "primary"}
            >
              <input type="hidden" name="require_approval" value={settings.require_approval ? "0" : "1"} />
            </ActionForm>
          </ActionPanel>
        }
      />
      <StatStrip
        label={t("page.figures")}
        items={VIEWS.filter((v) => v !== "all").map((v) => ({
          label: t(`offers.view.${v}`),
          value: countText(counts[v as keyof typeof counts]),
          href: `/offers?review=${v}`,
          tone: v === "pending" ? ("warn" as const) : v === "approved" ? ("good" as const) : undefined,
        }))}
      />

      {/* Said plainly when offers skip the check (staging report, S23). */}
      {!settings.require_approval && (
        <div role="note" className="rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-900">{t("offers.liveWithoutCheck")}</div>
      )}


      <ViewTabs
        label={t("page.filters")}
        items={VIEWS.map((v) => ({ href: `/offers?review=${v}`, label: t(`offers.view.${v}`), current: v === view }))}
      />

      <Card>
        {offers.items.length === 0 ? (
          <Empty title={view === "pending" ? t("offers.noneWaiting") : t("offers.none")} detail={view === "pending" ? t("offers.noneWaitingDetail") : undefined} />
        ) : (
          <>
            <Table
              caption={t("offers.title")}
              head={
                <tr>
                  <th className="pr-3">{t("offers.offer")}</th>
                  <th className="pr-3">{t("offers.restaurant")}</th>
                  <th className="pr-3">{t("offers.dates")}</th>
                  <th className="pr-3">{t("offers.review")}</th>
                  <th className="pr-3">{t("offers.decide")}</th>
                </tr>
              }
            >
              {offers.items.map((offer) => (
                <tr key={offer.id} className="align-top">
                  <td className="py-3 pr-3">
                    <p className="font-medium">{offer.customer_text.headline}</p>
                    <p className="text-xs text-black/60">{offer.name}</p>
                    {offer.customer_text.conditions.length > 0 && (
                      <ul className="mt-1 list-disc pl-4 text-xs text-black/60">
                        {offer.customer_text.conditions.map((c) => (
                          <li key={c}>{c}</li>
                        ))}
                      </ul>
                    )}
                  </td>
                  <td className="py-3 pr-3">
                    {offer.restaurant.name}
                    <span className="block text-xs text-black/60">{offer.branch?.name ?? t("offers.allBranches")}</span>
                  </td>
                  <td className="py-3 pr-3 text-xs text-black/70">
                    {shortDate(offer.starts_at, locale)} → {offer.ends_at ? shortDate(offer.ends_at, locale) : t("offers.noEnd")}
                    <span className="block">{offer.state_label}</span>
                    {offer.live_now && <Pill tone="good">{t("offers.liveNow")}</Pill>}
                  </td>
                  <td className="py-3 pr-3">
                    {offer.review_status && <Pill tone={TONE[offer.review_status]}>{t(`offers.view.${offer.review_status}`)}</Pill>}
                    {offer.review_note && <p className="mt-1 text-xs text-black/60">{offer.review_note}</p>}
                  </td>
                  <td className="py-3 pr-3">
                    {offer.review_status === "pending" ? (
                      <div className="flex flex-col gap-2">
                        <DecisionForm action={reviewOffer} label={t("offers.approve")} className="flex flex-wrap items-end gap-2">
                          <input type="hidden" name="offer" value={offer.id} />
                          <input type="hidden" name="decision" value="approve" />
                        </DecisionForm>
                        <DecisionForm action={reviewOffer} label={t("offers.reject")} danger confirm className="flex flex-wrap items-end gap-2">
                          <input type="hidden" name="offer" value={offer.id} />
                          <input type="hidden" name="decision" value="reject" />
                          <input
                            name="note"
                            required
                            maxLength={500}
                            aria-label={t("offers.reason")}
                            placeholder={t("offers.reason")}
                            className="min-w-44 rounded-lg border px-2.5 py-1.5 text-sm"
                          />
                        </DecisionForm>
                      </div>
                    ) : (
                      <span className="text-xs text-black/60">—</span>
                    )}
                  </td>
                </tr>
              ))}
            </Table>
            <Pager path="/offers" params={{ review: view }} page={page} perPage={offers.perPage} total={offers.total} shown={offers.items.length} />
          </>
        )}
      </Card>
    </>
  );
}
