import Link from "next/link";

import type { Locale } from "@/lib/format";
import { ActionForm, Field } from "@/components/action-form";
import { LiveMapView } from "@/components/live-map-view";
import { LoadFailure } from "@/components/load-failure";
import { FilterBar, FilterField, PageHeader, filterControl } from "@/components/page";
import { Card, Empty, Pill, Table } from "@/components/ui";
import { offerToDriver } from "@/lib/advanced-actions";
import type { LiveDriver, LiveOperations, LiveOrder } from "@/lib/advanced-types";
import { ApiError, ago, api, shortTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import { waitLength } from "@/lib/format";
import { codeLabel } from "@/lib/labels";
import type { City } from "@/lib/operations-types";
import { mapTiles } from "@/lib/zones-map";

export const dynamic = "force-dynamic";

const STAGES = ["", "waiting", "to_restaurant", "to_customer"] as const;
const VEHICLES = ["", "moto", "bicycle", "car"] as const;

/**
 * The live operations map (close-out): orders in progress and online drivers,
 * late ones first and marked, with the actions operations needs. Reassigning
 * and cancelling stay on the delivery page (with their reasons and rules);
 * giving an order to a chosen driver is here, and the driver still has to
 * accept it. The page reloads by itself when an order or delivery moves.
 *
 * The map is a real street map (Leaflet and OpenStreetMap, like the zones
 * page; admin design close-out). It used to be dots on a blank square.
 */
export default async function LiveMapPage({
  searchParams,
}: {
  searchParams: Promise<{ city?: string; stage?: string; late?: string; vehicle?: string; order?: string }>;
}) {
  const t = await getT();
  const locale = await getLocale();
  const filters = await searchParams;

  const query = new URLSearchParams();
  if (filters.city) query.set("city", filters.city);
  if (filters.stage && STAGES.includes(filters.stage as (typeof STAGES)[number])) query.set("stage", filters.stage);
  if (filters.late === "1") query.set("late_only", "1");
  if (filters.vehicle && VEHICLES.includes(filters.vehicle as (typeof VEHICLES)[number])) query.set("vehicle", filters.vehicle);

  let board: LiveOperations;
  let cities: City[] = [];
  try {
    [board, cities] = await Promise.all([
      api<LiveOperations>(`/admin/live-operations?${query}`),
      api<City[]>("/admin/cities").catch(() => []),
    ]);
  } catch (error) {
    return (
      <>
        <PageHeader title={t("lmap.title")} />
        <LoadFailure what={t("lmap.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />
      </>
    );
  }

  const drivers = board.drivers ?? [];
  const tiles = mapTiles();
  const selected = board.orders.find((o) => o.delivery_id === filters.order) ?? null;
  const freeDrivers = drivers.filter((d) => d.live_deliveries === 0 && d.location?.is_fresh);
  const keep = (extra: Record<string, string | undefined>) => {
    const params = new URLSearchParams();
    for (const [k, v] of Object.entries({ city: filters.city, stage: filters.stage, late: filters.late, vehicle: filters.vehicle, ...extra })) {
      if (v) params.set(k, v);
    }
    return `/live-map?${params}`;
  };

  return (
    <>
      <PageHeader title={t("lmap.title")} description={t("lmap.description")} />

      <section aria-label={t("lmap.mapTitle")} className="relative">
        {board.orders.length === 0 && drivers.length === 0 ? (
          <Card>
            <Empty title={t("lmap.nothingToDraw")} />
          </Card>
        ) : (
          <figure className="[&_[data-testid=live-map]]:h-[calc(100vh-12rem)] [&_[data-testid=live-map]]:min-h-[36rem] [&_[data-testid=live-map]]:rounded-2xl">
            <LiveMapView
              tileUrl={tiles.tileUrl}
              attribution={tiles.attribution}
              centre={centreOf(board.orders, drivers)}
              fitKey={filters.city ?? "all"}
              label={t("lmap.mapTitle")}
              orders={board.orders.map((o) => ({
                id: o.delivery_id,
                reference: o.order_reference ?? "",
                restaurant: o.restaurant ?? "",
                area: o.dropoff.area ?? "",
                from: branchPoint(o),
                to: dropoffPoint(o),
                late: o.late,
                waiting: o.stage_group === "waiting",
                selected: o.delivery_id === selected?.delivery_id,
                href: keep({ order: o.delivery_id }),
              }))}
              drivers={drivers.flatMap((d) =>
                d.location
                  ? [
                      {
                        id: d.driver_id,
                        name: d.name ?? "",
                        at: { lat: d.location.lat, lng: d.location.lng },
                        busy: d.live_deliveries > 0,
                        fresh: d.location.is_fresh,
                        label: !d.location.is_fresh ? t("lmap.legendStale") : d.live_deliveries > 0 ? t("lmap.busy") : t("lmap.free"),
                      },
                    ]
                  : [],
              )}
            />
            <div className="mt-3">
              <figcaption className="mt-3 flex flex-wrap gap-x-5 gap-y-1 text-xs text-black/65">
                <span className="inline-flex items-center gap-1.5">
                  <span aria-hidden="true" className="h-2.5 w-2.5 rounded-full bg-ink ring-2 ring-surface" />
                  {t("lmap.legendRestaurant")}
                </span>
                <span className="inline-flex items-center gap-1.5">
                  <span aria-hidden="true" className="h-3 w-3 rounded-full border-[3px] border-ink bg-surface" />
                  {t("lmap.legendDropoff")}
                </span>
                <span className="inline-flex items-center gap-1.5">
                  <span aria-hidden="true" className="h-2.5 w-2.5 rounded-full bg-success" />
                  {t("lmap.legendFree")}
                </span>
                <span className="inline-flex items-center gap-1.5">
                  <span aria-hidden="true" className="h-2.5 w-2.5 rounded-full bg-info" />
                  {t("lmap.legendBusy")}
                </span>
                <span className="inline-flex items-center gap-1.5">
                  <span aria-hidden="true" className="h-2.5 w-2.5 rounded-full bg-chart-compare" />
                  {t("lmap.legendStale")}
                </span>
                <span className="inline-flex items-center gap-1.5">
                  <span aria-hidden="true" className="h-0.5 w-4 bg-danger" />
                  {t("lmap.legendLate")}
                </span>
                <span className="inline-flex items-center gap-1.5">
                  <span aria-hidden="true" className="h-0 w-4 border-t-2 border-dashed border-black/50" />
                  {t("lmap.legendWaiting")}
                </span>
              </figcaption>
              <p className="mt-1 text-xs text-black/60">{t("lmap.roundedDropoff")}</p>
              {board.driver_positions_hidden && <p className="mt-1 text-xs text-amber-800">{t("lmap.positionsHidden")}</p>}
            </div>
          </figure>
        )}

        {/* The side panel over the map: the counts, then the filters. */}
        <div className="z-10 mt-4 w-full rounded-2xl border border-line bg-surface p-4 shadow-lg lg:absolute lg:right-4 lg:top-4 lg:mt-0 lg:w-[21rem]">
          <dl className="grid grid-cols-2 gap-2">
            <Link href={keep({ late: undefined, stage: undefined })} className="rounded-xl bg-muted p-3 hover:ring-1 hover:ring-line-strong">
              <dt className="text-xs text-ink-muted">{t("lmap.active")}</dt>
              <dd className="tl-num text-xl font-semibold text-ink">{board.counts.active}</dd>
            </Link>
            <Link href={keep({ late: "1" })} className={`rounded-xl p-3 hover:ring-1 hover:ring-line-strong ${board.counts.late > 0 ? "bg-danger-soft" : "bg-muted"}`}>
              <dt className="text-xs text-ink-muted">{t("lmap.late")}</dt>
              <dd className={`tl-num text-xl font-semibold ${board.counts.late > 0 ? "text-danger" : "text-ink"}`}>{board.counts.late}</dd>
            </Link>
            <Link href={keep({ stage: "waiting" })} className="rounded-xl bg-muted p-3 hover:ring-1 hover:ring-line-strong">
              <dt className="text-xs text-ink-muted">{t("lmap.waiting")}</dt>
              <dd className="tl-num text-xl font-semibold text-ink">{board.counts.waiting_for_driver}</dd>
            </Link>
            <div className="rounded-xl bg-muted p-3">
              <dt className="text-xs text-ink-muted">{t("lmap.onlineDrivers")}</dt>
              <dd className="tl-num text-xl font-semibold text-ink">
                {board.counts.online_drivers}
                <span className="ml-1.5 text-xs font-medium text-success">{t("lmap.freeDrivers", { count: board.counts.free_drivers })}</span>
              </dd>
            </div>
          </dl>
          <p className="mt-2 text-xs text-ink-subtle">{t("lmap.lateHint", { minutes: board.no_driver_after_minutes })}</p>
          <details className="mt-3 border-t border-line pt-3" open={Boolean(filters.city || filters.stage || filters.late || filters.vehicle)}>
            <summary className="cursor-pointer text-sm font-semibold text-ink">{t("lmap.filters")}</summary>
            <div className="mt-2 [&_form]:flex-col [&_form]:items-stretch">
            <FilterBar action="/live-map" active={Boolean(filters.city || filters.stage || filters.late || filters.vehicle)} submitLabel={t("lmap.apply")}>
              <FilterField label={t("lmap.city")}>
                <select name="city" defaultValue={filters.city ?? ""} className={filterControl}>
                  <option value="">{t("lmap.allCities")}</option>
                  {cities.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                    </option>
                  ))}
                </select>
              </FilterField>
              <FilterField label={t("lmap.stage")}>
                <select name="stage" defaultValue={filters.stage ?? ""} className={filterControl}>
                  {STAGES.map((s) => (
                    <option key={s} value={s}>
                      {s === "" ? t("lmap.allStages") : t(`lmap.stage_${s}`)}
                    </option>
                  ))}
                </select>
              </FilterField>
              <FilterField label={t("lmap.vehicle")}>
                <select name="vehicle" defaultValue={filters.vehicle ?? ""} className={filterControl}>
                  {VEHICLES.map((v) => (
                    <option key={v} value={v}>
                      {v === "" ? t("lmap.allVehicles") : codeLabel(t, "vehicle", v)}
                    </option>
                  ))}
                </select>
              </FilterField>
              <label className="flex min-h-9 items-center gap-2 self-end text-sm">
                <input type="checkbox" name="late" value="1" defaultChecked={filters.late === "1"} /> {t("lmap.lateOnly")}
              </label>
            </FilterBar>
            </div>
          </details>
        </div>
      </section>

      {selected && <SelectedOrder order={selected} freeDrivers={freeDrivers} locale={locale} />}

      <Card title={t("lmap.ordersTitle")}>
        {board.orders.length === 0 ? (
          <Empty title={t("lmap.noOrders")} />
        ) : (
          <Table
            head={
              <tr>
                <th className="py-2 pr-3">{t("lmap.order")}</th>
                <th className="py-2 pr-3">{t("lmap.stage")}</th>
                <th className="py-2 pr-3">{t("lmap.driver")}</th>
                <th className="py-2 pr-3">{t("lmap.arrival")}</th>
                <th className="py-2 pr-3" />
              </tr>
            }
          >
            {board.orders.map((o) => (
              <tr key={o.delivery_id} className={o.late ? "bg-red-50 align-top" : "align-top"}>
                <td className="py-2 pr-3">
                  <span className="font-medium">{o.order_reference}</span>
                  <span className="block text-xs text-black/60">
                    {o.restaurant} → {o.dropoff.area}
                  </span>
                </td>
                <td className="py-2 pr-3">
                  {t(`lmap.stage_${o.stage_group === "other" ? "waiting" : o.stage_group}`)}
                  {o.late && (
                    <span className="block">
                      <Pill tone="bad">{t(`lmap.late_${o.late_reason ?? "stuck"}`, { duration: waitLength(o.minutes_late, locale) })}</Pill>
                    </span>
                  )}
                </td>
                <td className="py-2 pr-3">{o.driver?.name ?? <span className="text-black/60">{t("lmap.noDriver")}</span>}</td>
                <td className="py-2 pr-3 text-black/60">
                  {o.dropoff_eta_at ? shortTime(o.dropoff_eta_at, locale) : "—"}
                  {o.placed_at && <span className="block text-xs">{t("lmap.placed", { ago: ago(o.placed_at, locale) })}</span>}
                </td>
                <td className="py-2 pr-3 text-xs">
                  <Link href={keep({ order: o.delivery_id })} className="underline">
                    {t("lmap.select")}
                  </Link>
                  <Link href={`/deliveries/${o.delivery_id}`} className="ml-3 underline">
                    {t("lmap.reassignOrCancel")}
                  </Link>
                </td>
              </tr>
            ))}
          </Table>
        )}
        {board.truncated && <p className="mt-2 text-xs text-amber-800">{t("lmap.truncated")}</p>}
      </Card>
    </>
  );
}

async function SelectedOrder({ order, freeDrivers, locale }: { order: LiveOrder; freeDrivers: LiveDriver[]; locale: Locale }) {
  const t = await getT();

  return (
    <Card title={t("lmap.selected", { reference: order.order_reference ?? "" })}>
      <p className="text-sm text-black/70">
        {order.restaurant} · {order.branch?.name} → {order.dropoff.area}
        {order.dropoff_eta_at && <> · {t("lmap.expectedAt", { time: shortTime(order.dropoff_eta_at, locale) })}</>}
      </p>
      {order.can_offer_to_driver ? (
        freeDrivers.length === 0 ? (
          <p className="mt-2 text-sm text-black/60">{t("lmap.noFreeDriver")}</p>
        ) : (
          <ActionForm action={offerToDriver} submitLabel={t("lmap.offer")} className="mt-3 flex flex-wrap items-end gap-2 text-sm">
            <input type="hidden" name="delivery" value={order.delivery_id} />
            <label className="flex flex-col text-xs">
              <span className="text-black/65">{t("lmap.chooseDriverLabel")}</span>
              <select name="driver_id" required className="rounded-lg border border-black/20 px-2 py-1 text-sm">
                {freeDrivers.map((d) => (
                  <option key={d.driver_id} value={d.driver_id}>
                    {d.name ?? d.driver_id} · {codeLabel(t, "vehicle", d.vehicle_type)}
                  </option>
                ))}
              </select>
            </label>
            <Field label={t("lmap.reason")} name="reason" required className="min-w-64" />
          </ActionForm>
        )
      ) : (
        <p className="mt-2 text-sm text-black/60">{t("lmap.collectedAlready")}</p>
      )}
      <p className="mt-2 text-xs text-black/60">{order.driver ? t("lmap.offerTakesOff") : t("lmap.offerExplain")}</p>
    </Card>
  );
}

/** Where the map starts before it frames the orders: their middle, or Kinshasa. */
function centreOf(orders: LiveOrder[], drivers: LiveDriver[]): { lat: number; lng: number } {
  const points = [
    ...orders.flatMap((o) => [branchPoint(o), dropoffPoint(o)]),
    ...drivers.map((d) => (d.location ? { lat: d.location.lat, lng: d.location.lng } : null)),
  ].filter((p): p is { lat: number; lng: number } => p !== null);
  if (points.length === 0) return { lat: -4.325, lng: 15.322 };
  return {
    lat: points.reduce((s, p) => s + p.lat, 0) / points.length,
    lng: points.reduce((s, p) => s + p.lng, 0) / points.length,
  };
}

function branchPoint(o: LiveOrder) {
  return o.branch && o.branch.lat !== null && o.branch.lng !== null ? { lat: o.branch.lat, lng: o.branch.lng } : null;
}

function dropoffPoint(o: LiveOrder) {
  return o.dropoff.lat !== null && o.dropoff.lng !== null ? { lat: o.dropoff.lat, lng: o.dropoff.lng } : null;
}
