import { BroadcastComposer } from "@/components/broadcast-composer";
import { ResumeBroadcast } from "@/components/resume-broadcast";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { PageHeader } from "@/components/page";
import { Pager, pageParam } from "@/components/pager";
import { ApiError, api, apiPage, shortDateTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import type { BroadcastRow, CityOption } from "@/lib/support-types";

export const dynamic = "force-dynamic";

const STATUS_TONE = { queued: "info", sending: "info", sent: "good", failed: "bad" } as const;

/**
 * Messages to many customers or drivers (tracker G-127, #51): write one,
 * count who it reaches, send it, and see what was sent before and how far
 * each went.
 */
export default async function MessagesPage({ searchParams }: { searchParams: Promise<{ page?: string }> }) {
  const t = await getT();
  const locale = await getLocale();
  const page = pageParam((await searchParams).page);

  let history: Awaited<ReturnType<typeof apiPage<BroadcastRow>>>;
  try {
    history = await apiPage<BroadcastRow>(`/admin/broadcasts?per_page=20&page=${page}`);
  } catch (error) {
    return <LoadFailure what={t("messages.what")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  let cities: CityOption[] = [];
  try {
    cities = await api<CityOption[]>("/customer/cities", { revalidate: 300 });
  } catch {
    cities = [];
  }

  return (
    <>
      <PageHeader title={t("messages.pageTitle")} description={t("desc.messages")} />

      <Card title={t("messages.new")}>
        <p className="mb-3 text-sm text-black/65">{t("messages.intro")}</p>
        <BroadcastComposer cities={cities} />
      </Card>

      <Card title={t("messages.history")}>
        {history.items.length === 0 ? (
          <Empty title={t("messages.none")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("messages.sentAt")}</th>
                <th className="py-2 pr-3">{t("messages.messageColumn")}</th>
                <th className="py-2 pr-3">{t("messages.audience")}</th>
                <th className="py-2 pr-3">{t("messages.reached")}</th>
                <th className="py-2 pr-3">{t("messages.statusColumn")}</th>
              </tr>
            }
          >
            {history.items.map((b) => (
              <tr key={b.id} className="align-top">
                <td className="py-2 pr-3 text-black/60">
                  {shortDateTime(b.created_at, locale)}
                  {b.sent_by && <span className="block text-xs">{t("customers.by", { name: b.sent_by })}</span>}
                </td>
                <td className="py-2 pr-3">
                  <span className="font-medium">{locale === "en" ? b.title_en : b.title_fr}</span>
                  <span className="block text-xs text-black/65">{locale === "en" ? b.body_en : b.body_fr}</span>
                </td>
                <td className="py-2 pr-3">
                  {t(b.audience === "drivers" ? "messages.drivers" : "messages.customers")}
                  <span className="block text-xs text-black/65">
                    {b.city ?? t("messages.allCities")} · {t(b.kind === "service" ? "messages.kindService" : "messages.kindOffers")}
                  </span>
                </td>
                <td className="py-2 pr-3 tabular-nums">
                  {t("messages.reachedLine", { people: b.recipients, expected: b.expected_recipients, phones: b.phones })}
                  {/* Why "0 phones" (staging report, S8). */}
                  {b.phones === 0 && b.recipients > 0 && <span className="block max-w-xs text-xs font-normal text-black/65">{t("messages.zeroPhonesShort")}</span>}
                </td>
                <td className="py-2 pr-3">
                  <Pill tone={STATUS_TONE[b.status]}>{t(`messages.status.${b.status}`)}</Pill>
                  {/* The API says whether it stalled: no progress for a while, not "started long ago" (NF-165). */}
                  {b.stalled && <span className="mt-1 block text-xs text-black/65">{t("messages.stalled")}</span>}
                  {(b.status === "failed" || b.stalled) && <ResumeBroadcast broadcastId={b.id} />}
                </td>
              </tr>
            ))}
          </Table>
        )}
        <Pager path="/messages" params={{}} page={page} perPage={history.perPage} total={history.total} shown={history.items.length} />
      </Card>
    </>
  );
}
