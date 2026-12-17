import Link from "next/link";

import { DispatchButton } from "@/components/dispatch-button";
import { Card, Empty, Pill, StatStrip, Table, Who } from "@/components/ui";
import { LoadFailure } from "@/components/load-failure";
import { ExportForm, mayExport } from "@/components/export-form";
import { currentUser } from "@/lib/session";
import { Pager, pageParam } from "@/components/pager";
import { ApiError, apiPage, countText, countsOf, money, shortDateTime } from "@/lib/api";
import { stageTone } from "@/lib/rules";
import type { AwaitingDispatch, DeliveryRow } from "@/lib/types";
import { getLocale, getT } from "@/lib/i18n/server";
import { PageHeader, ViewTabs, ActionPanel } from "@/components/page";

export const dynamic = "force-dynamic";

const STAGES = [
  "offerPending",
  "assigned",
  "toRestaurant",
  "atRestaurant",
  "pickedUp",
  "toCustomer",
  "arrived",
  "handover",
  "delivered",
  "cancelled",
  "reassigned",
];

export default async function DeliveriesPage({
  searchParams,
}: {
  searchParams: Promise<{ stage?: string; stuck?: string; needs_help?: string; grouped?: string; page?: string }>;
}) {
  const t = await getT();
  const locale = await getLocale();
  const filters = await searchParams;

  const pageNumber = pageParam(filters.page);
  const query = new URLSearchParams({ per_page: "50", page: String(pageNumber) });
  // Only stages the backend knows: an unrecognised one is a 422, and a filter
  // typed into the address bar should not break the page.
  if (filters.stage && STAGES.includes(filters.stage)) query.set("stage", filters.stage);
  if (filters.stuck === "1") query.set("stuck", "1");
  // Drivers who asked for help at the door (audit NF-102).
  if (filters.needs_help === "1") query.set("needs_help", "1");
  // Carried together with another order (grouped deliveries, G-124).
  if (filters.grouped === "1") query.set("grouped", "1");

  const liveCounts = await Promise.all([
    countsOf("/admin/deliveries", "needs_help", ["1"] as const),
    countsOf("/admin/deliveries", "stuck", ["1"] as const),
    countsOf("/admin/deliveries", "stage", ["toCustomer"] as const),
  ]).then(([help, stuck, road]) => ({ needsHelp: [help["1"]], stuck: [stuck["1"]], road: [road.toCustomer] }));
  let deliveries: DeliveryRow[];
  let total: number | null;
  let perPage = 50;

  try {
    const page = await apiPage<DeliveryRow>(`/admin/deliveries?${query}`);
    deliveries = page.items;
    total = page.total;
    perPage = page.perPage;
  } catch (error) {
    return (
      <LoadFailure
        what={t("src_deliveries_page.deliveries")}
        detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")}
      />
    );
  }

  /*
   * A separate call and a separate failure. These orders have no delivery row
   * at all, so the list below cannot show them however it is filtered - and
   * they are the ones with a customer actually waiting.
   */
  let waiting: AwaitingDispatch[] | null = null;
  try {
    waiting = (await apiPage<AwaitingDispatch>("/admin/orders/awaiting-dispatch?per_page=100")).items;
  } catch {
    waiting = null;
  }

  return (
    <>
      <PageHeader
        title={t("src_layout.deliveries")}
        description={t("desc.deliveries")}
        badges={<Pill>{total === null ? t("manual.shown", { count: deliveries.length }) : t("manual.inTotal", { count: total })}</Pill>}
        actions={mayExport((await currentUser())?.permissions ?? null) ? (<ActionPanel label={t("page.download")}>
            <ExportForm
              kind="deliveries"
              filters={{
                stage: filters.stage && STAGES.includes(filters.stage) ? filters.stage : undefined,
                stuck: filters.stuck === "1" ? "1" : undefined,
                needs_help: filters.needs_help === "1" ? "1" : undefined,
              }}
              permissions={(await currentUser())?.permissions ?? null}
            />
          </ActionPanel>) : undefined}
      />

      <StatStrip
        label={t("page.filters")}
        items={[
          { label: t("src_page.waiting_for_a_driver"), value: waiting === null ? "—" : String(waiting.length), tone: waiting?.length ? "warn" : undefined },
          { label: t("delivery.needsHelp"), value: countText(liveCounts.needsHelp.at(0) ?? null, locale), tone: liveCounts.needsHelp.at(0) ? "bad" : undefined, href: "/deliveries?needs_help=1" },
          { label: t("src_deliveries_page.not_moving"), value: countText(liveCounts.stuck.at(0) ?? null, locale), tone: liveCounts.stuck.at(0) ? "warn" : undefined, href: "/deliveries?stuck=1" },
          { label: t("chip.toCustomer"), value: countText(liveCounts.road.at(0) ?? null, locale), href: "/deliveries?stage=toCustomer" },
        ]}
      />

      <Card title={t("src_page.waiting_for_a_driver")}>
        {waiting === null ? (
          <p className="text-sm text-black/60">
            {t("src_deliveries_page.this_queue_could_not_be_loaded_the_deliv")}
          </p>
        ) : waiting.length === 0 ? (
          <p className="text-sm text-black/60">
            {t("src_deliveries_page.nothing_is_sitting_ready_without_a_drive")}
          </p>
        ) : (
          <>
            <p className="mb-3 text-sm text-black/60">
              {t("src_deliveries_page.the_kitchen_has_finished_these_and_no_dr")}
            </p>

            <Table
              head={
                <tr>
                  <th className="py-2 pr-3">{t("src_deliveries_page.order")}</th>
                  <th className="py-2 pr-3">{t("src_c_promotion_create.restaurant")}</th>
                  <th className="py-2 pr-3">{t("src_deliveries_page.total")}</th>
                  <th className="py-2 pr-3">{t("src_deliveries_page.ready_for")}</th>
                  <th className="py-2 pr-3">{t("src_deliveries_page.send_it_out")}</th>
                </tr>
              }
            >
              {waiting.map((order) => (
                <tr key={order.id} className="align-top">
                  <td className="py-2 pr-3 font-semibold">{order.reference}</td>
                  <td className="py-2 pr-3">
                    {order.restaurant ? <Who name={order.restaurant} detail={order.branch ?? undefined} size={30} /> : "—"}
                  </td>
                  <td className="py-2 pr-3 tabular-nums">{money(order.total_centimes)}</td>
                  <td className="py-2 pr-3 text-black/60">
                    {order.ready_for_seconds === null
                      ? "—"
                      : t("manual.minutes", { minutes: Math.max(0, Math.round(order.ready_for_seconds / 60)) })}
                  </td>
                  <td className="py-2 pr-3">
                    <DispatchButton orderId={order.id} reference={order.reference} />
                  </td>
                </tr>
              ))}
            </Table>
          </>
        )}
      </Card>

      <ViewTabs
        label={t("page.filters")}
        items={[
          { href: "/deliveries", label: t("src_deliveries_page.all"), current: !filters.stage && filters.stuck !== "1" && filters.needs_help !== "1" && filters.grouped !== "1" },
          { href: "/deliveries?needs_help=1", label: t("delivery.needsHelp"), current: filters.needs_help === "1" },
          { href: "/deliveries?stuck=1", label: t("src_deliveries_page.not_moving"), current: filters.stuck === "1" },
          { href: "/deliveries?grouped=1", label: t("delivery.grouped"), current: filters.grouped === "1" },
          ...(["offerPending", "assigned", "toCustomer", "delivered", "cancelled"] as const).map((stage) => ({
            href: `/deliveries?stage=${stage}`,
            label: t(`chip.${stage}`),
            current: filters.stage === stage,
          })),
        ]}
      />

      <Card>
        {deliveries.length === 0 ? (
          <Empty
            title={t("src_deliveries_page.no_deliveries_match_this_filter")}
            detail={t("src_deliveries_page.that_is_the_backend_s_answer_not_a_faile")}
          />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("src_deliveries_page.order")}</th>
                <th className="py-2 pr-3">{t("src_deliveries_page.stage")}</th>
                <th className="py-2 pr-3">{t("src_c_promotion_create.restaurant")}</th>
                <th className="py-2 pr-3">{t("src_drivers_page.driver")}</th>
                <th className="py-2 pr-3">{t("src_deliveries_page.payout")}</th>
                <th className="py-2 pr-3">{t("src_deliveries_page.updated")}</th>
              </tr>
            }
          >
            {deliveries.map((delivery) => (
              <tr key={delivery.id} className="align-top">
                <td className="py-2 pr-3 font-medium">
                  <Link href={`/deliveries/${delivery.id}`} className="font-semibold text-ink hover:underline">
                    {delivery.order_reference ?? delivery.id.slice(0, 8)}
                  </Link>
                  {delivery.group && delivery.group.deliveries.length > 0 ? (
                    <span className="block text-xs font-normal text-black/65">
                      {t("delivery.groupedWith", {
                        references: delivery.group.deliveries.map((other) => other.order_reference ?? other.id.slice(0, 8)).join(", "),
                      })}
                    </span>
                  ) : null}
                </td>
                <td className="py-2 pr-3">
                  <Pill tone={stageTone(delivery.stage)}>{delivery.stage_label}</Pill>
                </td>
                <td className="py-2 pr-3">
                  {delivery.restaurant ? <Who name={delivery.restaurant} detail={delivery.branch ?? undefined} size={30} /> : "—"}
                </td>
                <td className="py-2 pr-3">
                  {delivery.driver?.name ? (
                    <Who name={delivery.driver.name} size={30} />
                  ) : (
                    <span className="text-black/65">{t("src_deliveries_page.not_assigned")}</span>
                  )}
                </td>
                <td className="py-2 pr-3 tabular-nums">{money(delivery.payout_centimes)}</td>
                <td className="py-2 pr-3 text-black/60">{shortDateTime(delivery.updated_at, locale)}</td>
              </tr>
            ))}
          </Table>
        )}
        <Pager
          path="/deliveries"
          params={{
            stage: query.get("stage") ?? undefined,
            stuck: query.get("stuck") ?? undefined,
            needs_help: query.get("needs_help") ?? undefined,
            grouped: query.get("grouped") ?? undefined,
          }}
          page={pageNumber}
          perPage={perPage}
          total={total}
          shown={deliveries.length}
        />
      </Card>
    </>
  );
}
