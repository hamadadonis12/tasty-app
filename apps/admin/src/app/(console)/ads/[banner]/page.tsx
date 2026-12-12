import Link from "next/link";

import { ActionForm } from "@/components/action-form";
import { AdBannerDelete } from "@/components/ad-banner-delete";
import { AdBannerForm, type AdFormChoices } from "@/components/ad-banner-form";
import { LoadFailure } from "@/components/load-failure";
import { Card, Pill, Stat, StatRow, Table } from "@/components/ui";
import { replaceBannerImage, setBannerActive } from "@/lib/ad-actions";
import type { AdBanner } from "@/lib/ad-types";
import { bannerState, targetText, whereText } from "@/lib/ad-words";
import { ApiError, api, apiPage } from "@/lib/api";
import { getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

/** One banner: its picture, its counts per day, and the form to change it. */
export default async function AdPage({ params }: { params: Promise<{ banner: string }> }) {
  const t = await getT();
  const { banner: id } = await params;
  let banner: AdBanner;
  let choices: AdFormChoices;

  try {
    [banner, choices] = await Promise.all([
      api<AdBanner>(`/admin/ads/${encodeURIComponent(id)}`),
      apiPage<AdBanner>("/admin/ads?per_page=1").then((page) => page.meta as unknown as AdFormChoices),
    ]);
  } catch (error) {
    return <LoadFailure what={t("ads.thisBanner")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const state = bannerState(banner, t);

  return (
    <>
      <div className="flex flex-wrap items-center justify-between gap-3">
        <div>
          <Link href="/ads" className="text-sm underline">
            {t("ads.title")}
          </Link>
          <h1 className="text-xl font-semibold">{banner.title}</h1>
          <p className="text-sm text-black/70">
            {banner.placement_label} · {targetText(banner, t)} · {whereText(banner, t)}
          </p>
        </div>
        <Pill tone={state.tone}>{state.label}</Pill>
      </div>

      <StatRow>
        <Stat label={t("ads.seen")} value={String(banner.stats.impressions)} />
        <Stat label={t("ads.taps")} value={String(banner.stats.taps)} />
        <Stat label={t("ads.tapRateLabel")} value={banner.stats.tap_rate_percent === null ? "—" : `${banner.stats.tap_rate_percent} %`} hint={t("ads.tapRateHint")} />
      </StatRow>

      <Card title={t("ads.picture")}>
        {banner.image_url ? (
          // eslint-disable-next-line @next/next/no-img-element
          <img src={banner.image_url} alt={banner.title} className="aspect-[2/1] w-full max-w-xl rounded-xl object-cover" />
        ) : (
          <p className="text-sm text-black/60">{t("ads.noPicture")}</p>
        )}
        <div className="mt-3 flex flex-wrap gap-4">
          <ActionForm action={replaceBannerImage} submitLabel={t("ads.replacePicture")} tone="quiet">
            <input type="hidden" name="id" value={banner.id} />
            <input type="file" name="image" accept="image/jpeg,image/png,image/webp" aria-label={t("ads.picture")} className="text-sm" />
          </ActionForm>
          <ActionForm action={setBannerActive} submitLabel={banner.active ? t("ads.pause") : t("ads.resume")} tone="quiet">
            <input type="hidden" name="id" value={banner.id} />
            <input type="hidden" name="active" value={banner.active ? "0" : "1"} />
          </ActionForm>
          <AdBannerDelete id={banner.id} />
        </div>
      </Card>

      <Card title={t("ads.daily")}>
        {(banner.daily ?? []).length === 0 ? (
          <p className="text-sm text-black/60">{t("ads.noCountsYet")}</p>
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("ads.day")}</th>
                <th className="py-2 pr-3">{t("ads.seen")}</th>
                <th className="py-2 pr-3">{t("ads.taps")}</th>
              </tr>
            }
          >
            {(banner.daily ?? []).map((row) => (
              <tr key={row.day}>
                <td className="py-1 pr-3">{row.day}</td>
                <td className="py-1 pr-3 tabular-nums">{row.impressions}</td>
                <td className="py-1 pr-3 tabular-nums">{row.taps}</td>
              </tr>
            ))}
          </Table>
        )}
      </Card>

      <Card title={t("ads.change")}>
        <AdBannerForm choices={choices} banner={banner} />
      </Card>
    </>
  );
}
