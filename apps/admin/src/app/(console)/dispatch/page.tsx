import { Card, Empty, Pill, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { PageHeader } from "@/components/page";
import { Pager, pageParam } from "@/components/pager";
import { ApiError, apiPage, shortDateTime } from "@/lib/api";
import { codeLabel } from "@/lib/labels";
import type { DispatchOffer } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

function tone(status: string) {
  if (status === "accepted") return "good" as const;
  if (status === "offered") return "info" as const;
  if (status === "declined" || status === "expired") return "warn" as const;
  return "neutral" as const;
}

/**
 * Every offer sent to drivers, newest first (audit AP-13): who was asked,
 * in what order, and what they answered.
 */
export default async function DispatchPage({ searchParams }: { searchParams: Promise<{ page?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const pageNumber = pageParam((await searchParams).page);
  let offers: DispatchOffer[];
  let paging: { perPage: number; total: number | null };

  try {
    const result = await apiPage<DispatchOffer>(`/admin/dispatch/offers?per_page=50&page=${pageNumber}`);
    offers = result.items;
    paging = { perPage: result.perPage, total: result.total };
  } catch (error) {
    return <LoadFailure what={t("dispatch.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <PageHeader title={t("dispatch.title")} description={t("desc.dispatch")} />
      <Card title={t("dispatch.title")}>
        {offers.length === 0 ? (
          <Empty title={t("dispatch.none")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("dispatch.order")}</th>
                <th className="py-2 pr-3">{t("dispatch.driver")}</th>
                <th className="py-2 pr-3">{t("dispatch.rank")}</th>
                <th className="py-2 pr-3">{t("dispatch.answer")}</th>
                <th className="py-2 pr-3">{t("dispatch.offeredAt")}</th>
              </tr>
            }
          >
            {offers.map((offer) => (
              <tr key={offer.id}>
                <td className="py-2 pr-3 font-medium">
                  {offer.order_reference ?? "—"}
                  {offer.grouped_with_reference ? (
                    <span className="block text-xs font-normal text-black/65">
                      {t("dispatch.groupedWith", { reference: offer.grouped_with_reference, minutes: offer.group_extra_minutes ?? 0 })}
                    </span>
                  ) : null}
                </td>
                <td className="py-2 pr-3">{offer.driver ?? "—"}</td>
                <td className="py-2 pr-3 tabular-nums">{offer.rank}</td>
                <td className="py-2 pr-3">
                  <Pill tone={tone(offer.status)}>{codeLabel(t, "offer", offer.status)}</Pill>
                </td>
                <td className="py-2 pr-3 text-black/65">{shortDateTime(offer.offered_at, locale)}</td>
              </tr>
            ))}
          </Table>
        )}
        <Pager path="/dispatch" params={{}} page={pageNumber} perPage={paging.perPage} total={paging.total} shown={offers.length} />
      </Card>
    </>
  );
}
