import { LoadFailure } from "@/components/load-failure";
import { ApiError, api } from "@/lib/api";
import { getT } from "@/lib/i18n/server";
import { zoneFeatures } from "@/lib/zones-data";
import { mapTiles } from "@/lib/zones-map";
import type { ZoneFeature, ZoneList } from "@/lib/zones-types";

import { ZoneEditor } from "../zone-editor";
import { PageHeader } from "@/components/page";

export const dynamic = "force-dynamic";

/** Draw a new delivery zone (enterprise gaps A4). */
export default async function NewZonePage({ searchParams }: { searchParams: Promise<{ city?: string }> }) {
  const t = await getT();
  const { city } = await searchParams;
  let list: ZoneList;

  try {
    list = await api<ZoneList>("/admin/zones");
  } catch (error) {
    return <LoadFailure what={t("zones.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const cityId = list.cities.some((c) => c.id === city) ? city! : (list.cities[0]?.id ?? "");
  const others: ZoneFeature[] = await zoneFeatures(cityId);

  return (
    <>
      <PageHeader title={t("zones.newTitle")} breadcrumbs={[{ label: t("zones.title"), href: "/zones" }]} description={t("zones.newIntro")} />
      <ZoneEditor kind="create" cities={list.cities} cityId={cityId} others={others} {...mapTiles()} />
    </>
  );
}
