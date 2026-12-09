import Link from "next/link";

import { DecisionForm } from "@/components/decision-form";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { Pager, pageParam } from "@/components/pager";
import { ApiError, apiPage, shortDateTime } from "@/lib/api";
import { redeliverWebhook } from "@/lib/partner-actions";
import type { PartnerWebhookDelivery } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";

export const dynamic = "force-dynamic";

const STATUS_LABEL = {
  pending: "partners.delivery.pending",
  succeeded: "partners.delivery.succeeded",
  failed: "partners.delivery.failed",
  dead: "partners.delivery.dead",
} as const;

function tone(status: PartnerWebhookDelivery["status"]) {
  if (status === "succeeded") return "good" as const;
  if (status === "pending") return "info" as const;
  if (status === "failed") return "warn" as const;
  return "bad" as const;
}

/**
 * What was sent to one partner webhook, newest first, with each answer
 * (tracker G-126). An event can be sent again from here.
 */
export default async function WebhookLogPage({
  params,
  searchParams,
}: {
  params: Promise<{ app: string; endpoint: string }>;
  searchParams: Promise<{ page?: string }>;
}) {
  const t = await getT();
  const locale = await getLocale();
  const { app, endpoint } = await params;
  const pageNumber = pageParam((await searchParams).page);
  let deliveries: PartnerWebhookDelivery[];
  let paging: { perPage: number; total: number | null };

  try {
    const result = await apiPage<PartnerWebhookDelivery>(`/admin/partners/${app}/webhooks/${endpoint}/deliveries?per_page=50&page=${pageNumber}`);
    deliveries = result.items;
    paging = { perPage: result.perPage, total: result.total };
  } catch (error) {
    return <LoadFailure what={t("partners.log")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  return (
    <>
      <Link href="/partners" className="text-sm underline">
        {t("partners.title")}
      </Link>
      <h1 className="text-xl font-semibold">{t("partners.log")}</h1>
      <Card title={t("partners.log")}>
        {deliveries.length === 0 ? (
          <Empty title={t("partners.noDeliveries")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("partners.event")}</th>
                <th className="py-2 pr-3">{t("partners.status")}</th>
                <th className="py-2 pr-3">{t("partners.answer")}</th>
                <th className="py-2 pr-3">{t("partners.when")}</th>
                <th className="py-2 pr-3" />
              </tr>
            }
          >
            {deliveries.map((delivery) => (
              <tr key={delivery.id} className="align-top">
                <td className="py-2 pr-3">
                  <code className="text-xs">{delivery.event_type}</code>
                  <span className="block text-xs text-black/60">{delivery.event_id}</span>
                </td>
                <td className="py-2 pr-3">
                  <Pill tone={tone(delivery.status)}>{t(STATUS_LABEL[delivery.status])}</Pill>
                  <span className="block text-xs text-black/60">{t("partners.attempts", { count: delivery.attempts })}</span>
                </td>
                <td className="py-2 pr-3 text-xs">
                  {delivery.last_status_code ?? "—"}
                  {delivery.last_duration_ms !== null && ` · ${delivery.last_duration_ms} ms`}
                  {delivery.last_error && <span className="block text-red-800">{delivery.last_error}</span>}
                </td>
                <td className="py-2 pr-3 text-xs text-black/65">
                  {shortDateTime(delivery.delivered_at ?? delivery.created_at, locale)}
                  {delivery.next_attempt_at && (
                    <span className="block">{t("partners.nextTry", { when: shortDateTime(delivery.next_attempt_at, locale) })}</span>
                  )}
                </td>
                <td className="py-2 pr-3">
                  {delivery.status !== "pending" && (
                    <DecisionForm action={redeliverWebhook} label={t("partners.sendAgain")}>
                      <input type="hidden" name="app" value={app} />
                      <input type="hidden" name="endpoint" value={endpoint} />
                      <input type="hidden" name="delivery" value={delivery.id} />
                    </DecisionForm>
                  )}
                </td>
              </tr>
            ))}
          </Table>
        )}
        <Pager path={`/partners/${app}/webhooks/${endpoint}`} params={{}} page={pageNumber} perPage={paging.perPage} total={paging.total} shown={deliveries.length} />
      </Card>
    </>
  );
}
