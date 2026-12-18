import Link from "next/link";

import { ActionForm } from "@/components/action-form";
import { AdBannerForm, type AdFormChoices } from "@/components/ad-banner-form";
import { LoadFailure } from "@/components/load-failure";
import { PageHeader, ActionPanel } from "@/components/page";
import { Pager, pageParam } from "@/components/pager";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { setBannerActive } from "@/lib/ad-actions";
import type { AdBanner } from "@/lib/ad-types";
import { ApiError, apiPage, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import { bannerState, targetText, whereText } from "@/lib/ad-words";

export const dynamic = "force-dynamic";

/**
 * Promoted banners in the customer app (owner request, like HungerStation):
 * the Home carousel and the "Picked for you" row, with how often each was
 * seen and tapped.
 */
export default async function AdsPage({ searchParams }: { searchParams: Promise<{ page?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const pageNumber = pageParam((await searchParams).page);
  let banners: AdBanner[];
  let paging: { perPage: number; total: number | null };
  let choices: AdFormChoices;

  try {
    const result = await apiPage<AdBanner>(`/admin/ads?per_page=50&page=${pageNumber}`);
    banners = result.items;
    paging = { perPage: result.perPage, total: result.total };
    choices = result.meta as unknown as AdFormChoices;
  } catch (error) {
    return <LoadFailure what={t("ads.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <PageHeader title={t("ads.title")} description={t("ads.intro")}  actions={<ActionPanel primary label={t("ads.new")} title={t("ads.new")}>
        <AdBannerForm choices={choices} />
      </ActionPanel>} />

      <Card title={t("ads.list")}>
        {banners.length === 0 ? (
          <Empty title={t("ads.none")} detail={t("ads.noneDetail")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("ads.banner")}</th>
                <th className="py-2 pr-3">{t("ads.placement")}</th>
                <th className="py-2 pr-3">{t("ads.target")}</th>
                <th className="py-2 pr-3">{t("ads.where")}</th>
                <th className="py-2 pr-3">{t("ads.when")}</th>
                <th className="py-2 pr-3">{t("ads.seenTapped")}</th>
                <th className="py-2 pr-3">{t("ads.state")}</th>
              </tr>
            }
          >
            {banners.map((banner) => {
              const state = bannerState(banner, t);
              return (
                <tr key={banner.id} className="align-top">
                  <td className="py-2 pr-3">
                    <div className="flex items-start gap-2">
                      {banner.image_url && (
                        // eslint-disable-next-line @next/next/no-img-element
                        <img src={banner.image_url} alt="" className="h-10 w-20 rounded object-cover" />
                      )}
                      <Link href={`/ads/${banner.id}`} className="font-medium underline">
                        {banner.title}
                      </Link>
                    </div>
                  </td>
                  <td className="py-2 pr-3">
                    {banner.placement_label}
                    <span className="block text-xs text-black/60">{t("ads.positionShort", { position: banner.position })}</span>
                  </td>
                  <td className="py-2 pr-3">{targetText(banner, t)}</td>
                  <td className="py-2 pr-3 text-black/70">{whereText(banner, t)}</td>
                  <td className="py-2 pr-3 text-black/60">
                    {shortDateTime(banner.starts_at, locale)} → {banner.ends_at ? shortDateTime(banner.ends_at, locale) : t("ads.noEnd")}
                  </td>
                  <td className="py-2 pr-3 tabular-nums">
                    {t("ads.counts", { seen: banner.stats.impressions, taps: banner.stats.taps })}
                    {banner.stats.tap_rate_percent !== null && (
                      <span className="block text-xs text-black/60">{t("ads.tapRate", { rate: banner.stats.tap_rate_percent })}</span>
                    )}
                  </td>
                  <td className="space-y-1 py-2 pr-3">
                    <Pill tone={state.tone}>{state.label}</Pill>
                    <ActionForm action={setBannerActive} submitLabel={banner.active ? t("ads.pause") : t("ads.resume")} tone="quiet">
                      <input type="hidden" name="id" value={banner.id} />
                      <input type="hidden" name="active" value={banner.active ? "0" : "1"} />
                    </ActionForm>
                  </td>
                </tr>
              );
            })}
          </Table>
        )}
        <Pager path="/ads" params={{}} page={pageNumber} perPage={paging.perPage} total={paging.total} shown={banners.length} />
        <p className="mt-3 text-xs text-black/65">{t("ads.countsNote")}</p>
      </Card>

    </>
  );
}
