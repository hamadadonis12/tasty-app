import Link from "next/link";

import { ActionForm, Field } from "@/components/action-form";
import { LoadFailure } from "@/components/load-failure";
import { Card, Empty, Pill, Stat, StatRow, Table } from "@/components/ui";
import { offerToDriver } from "@/lib/advanced-actions";
import type { LiveDriver, LiveOperations, LiveOrder } from "@/lib/advanced-types";
import { ApiError, ago, api, shortTime } from "@/lib/api";
import { getLocale, getT } from "@/lib/i18n/server";
import { codeLabel } from "@/lib/labels";
import { project } from "@/lib/map-projection";
import type { City } from "@/lib/operations-types";

export const dynamic = "force-dynamic";

const STAGES = ["", "waiting", "to_restaurant", "to_customer"] as const;
const VEHICLES = ["", "moto", "bicycle", "car"] as const;

/**
 * The live operations map (close-out): orders in progress and online drivers,
 * late ones first and marked, with the actions operations needs. Reassigning
 * and cancelling stay on the delivery page (with their reasons and rules);
 * giving an order to a chosen driver is here, and the driver still has to
 * accept it. The page reloads by itself when an order or delivery moves.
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
    return <LoadFailure what={t("lmap.title")} detail={error instanceof ApiError ? error.message : t("src_page.unknown_error")} />;
  }

  const drivers = board.drivers ?? [];
  const map = project([
    ...board.orders.flatMap((o) => [branchPoint(o), dropoffPoint(o)]),
    ...drivers.map((d) => d.location),
  ]);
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
      <h1 className="text-xl font-semibold">{t("lmap.title")}</h1>

      <StatRow>
        <Stat label={t("lmap.active")} value={String(board.counts.active)} />
        <Stat label={t("lmap.late")} value={String(board.counts.late)} hint={t("lmap.lateHint", { minutes: board.no_driver_after_minutes })} />
        <Stat label={t("lmap.waiting")} value={String(board.counts.waiting_for_driver)} />
        <Stat label={t("lmap.onlineDrivers")} value={String(board.counts.online_drivers)} hint={t("lmap.freeDrivers", { count: board.counts.free_drivers })} />
      </StatRow>

      <Card>
        <form method="get" className="flex flex-wrap items-end gap-3 text-sm">
          <label className="flex flex-col text-xs">
            <span className="text-black/65">{t("lmap.city")}</span>
            <select name="city" defaultValue={filters.city ?? ""} className="rounded-lg border border-black/20 px-2 py-1 text-sm">
              <option value="">{t("lmap.allCities")}</option>
              {cities.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </select>
          </label>
          <label className="flex flex-col text-xs">
            <span className="text-black/65">{t("lmap.stage")}</span>
            <select name="stage" defaultValue={filters.stage ?? ""} className="rounded-lg border border-black/20 px-2 py-1 text-sm">
              {STAGES.map((s) => (
                <option key={s} value={s}>
                  {s === "" ? t("lmap.allStages") : t(`lmap.stage_${s}`)}
                </option>
              ))}
            </select>
          </label>
          <label className="flex flex-col text-xs">
            <span className="text-black/65">{t("lmap.vehicle")}</span>
            <select name="vehicle" defaultValue={filters.vehicle ?? ""} className="rounded-lg border border-black/20 px-2 py-1 text-sm">
              {VEHICLES.map((v) => (
                <option key={v} value={v}>
                  {v === "" ? t("lmap.allVehicles") : codeLabel(t, "vehicle", v)}
                </option>
              ))}
            </select>
          </label>
          <label className="flex items-center gap-1 text-xs">
            <input type="checkbox" name="late" value="1" defaultChecked={filters.late === "1"} /> {t("lmap.lateOnly")}
          </label>
          <button type="submit" className="rounded-lg bg-ink px-3 py-1.5 text-xs font-semibold text-white">
            {t("lmap.apply")}
          </button>
        </form>
      </Card>

      <Card title={t("lmap.mapTitle")}>
        {map.widthKm === 0 ? (
          <Empty title={t("lmap.nothingToDraw")} />
        ) : (
          <figure>
            <svg viewBox={`0 0 ${map.width} ${map.height}`} className="h-auto w-full rounded-xl bg-slate-50" role="img" aria-label={t("lmap.mapTitle")}>
              {board.orders.map((o) => {
                const from = map.place(branchPoint(o));
                const to = map.place(dropoffPoint(o));
                if (!from || !to) return null;
                return <line key={`l-${o.delivery_id}`} x1={from.x} y1={from.y} x2={to.x} y2={to.y} stroke={o.late ? "#b91c1c" : "#94a3b8"} strokeWidth={o.late ? 2 : 1} strokeDasharray={o.stage_group === "waiting" ? "4 3" : undefined} />;
              })}
              {board.orders.map((o) => {
                const at = map.place(branchPoint(o));
                return at ? (
                  <a key={`b-${o.delivery_id}`} href={keep({ order: o.delivery_id })}>
                    <rect x={at.x - 5} y={at.y - 5} width={10} height={10} fill={o.late ? "#b91c1c" : "#0f172a"}>
                      <title>{`${o.restaurant ?? ""} · ${o.order_reference ?? ""}`}</title>
                    </rect>
                  </a>
                ) : null;
              })}
              {board.orders.map((o) => {
                const at = map.place(dropoffPoint(o));
                return at ? (
                  <a key={`d-${o.delivery_id}`} href={keep({ order: o.delivery_id })}>
                    <circle cx={at.x} cy={at.y} r={o.delivery_id === selected?.delivery_id ? 8 : 5} fill="white" stroke={o.late ? "#b91c1c" : "#0f172a"} strokeWidth={2}>
                      <title>{`${o.order_reference ?? ""} · ${o.dropoff.area ?? ""}`}</title>
                    </circle>
                  </a>
                ) : null;
              })}
              {drivers.map((d) => {
                const at = map.place(d.location);
                return at ? (
                  <circle key={`v-${d.driver_id}`} cx={at.x} cy={at.y} r={4} fill={!d.location?.is_fresh ? "#cbd5e1" : d.live_deliveries > 0 ? "#2563eb" : "#059669"}>
                    <title>{`${d.name ?? ""} · ${d.live_deliveries > 0 ? t("lmap.busy") : t("lmap.free")}`}</title>
                  </circle>
                ) : null;
              })}
            </svg>
            <figcaption className="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-black/65">
              <span>■ {t("lmap.legendRestaurant")}</span>
              <span>○ {t("lmap.legendDropoff")}</span>
              <span className="text-emerald-700">● {t("lmap.legendFree")}</span>
              <span className="text-blue-700">● {t("lmap.legendBusy")}</span>
              <span className="text-slate-400">● {t("lmap.legendStale")}</span>
              <span className="text-red-700">— {t("lmap.legendLate")}</span>
              <span>{t("lmap.scale", { km: map.widthKm })}</span>
            </figcaption>
            <p className="mt-1 text-xs text-black/55">{t("lmap.noTiles")}</p>
            {board.driver_positions_hidden && <p className="mt-1 text-xs text-amber-800">{t("lmap.positionsHidden")}</p>}
          </figure>
        )}
      </Card>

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
                      <Pill tone="bad">{t(`lmap.late_${o.late_reason ?? "stuck"}`, { minutes: o.minutes_late })}</Pill>
                    </span>
                  )}
                </td>
                <td className="py-2 pr-3">{o.driver?.name ?? <span className="text-black/50">{t("lmap.noDriver")}</span>}</td>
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

async function SelectedOrder({ order, freeDrivers, locale }: { order: LiveOrder; freeDrivers: LiveDriver[]; locale: "en" | "fr" }) {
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
      <p className="mt-2 text-xs text-black/55">{order.driver ? t("lmap.offerTakesOff") : t("lmap.offerExplain")}</p>
    </Card>
  );
}

function branchPoint(o: LiveOrder) {
  return o.branch && o.branch.lat !== null && o.branch.lng !== null ? { lat: o.branch.lat, lng: o.branch.lng } : null;
}

function dropoffPoint(o: LiveOrder) {
  return o.dropoff.lat !== null && o.dropoff.lng !== null ? { lat: o.dropoff.lat, lng: o.dropoff.lng } : null;
}
