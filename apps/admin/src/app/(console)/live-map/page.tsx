import Link from "next/link";

import type { Locale } from "@/lib/format";
import { ActionForm, Field } from "@/components/action-form";
import { Popover } from "@/components/menus";
import { LiveMapView } from "@/components/live-map-view";
import { LoadFailure } from "@/components/load-failure";
import { FilterBar, FilterField, PageHeader, filterControl } from "@/components/page";
import { RevealPhone } from "@/components/reveal-phone";
import { Card, initials } from "@/components/ui";
import { mayRevealPhone } from "@/lib/contact";
import { currentUser } from "@/lib/session";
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
  searchParams: Promise<{ city?: string; stage?: string; late?: string; vehicle?: string; order?: string; show?: string; driver?: string }>;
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
    for (const [k, v] of Object.entries({ city: filters.city, stage: filters.stage, late: filters.late, vehicle: filters.vehicle, show: filters.show, ...extra })) {
      if (v) params.set(k, v);
    }
    return `/live-map?${params}`;
  };

  // Beside the map (portal redesign): nearest drivers, companies, pickup wait, busy fee.
  type Extras = {
    nearest: Record<string, { driver_id: string; name: string; km: number }[]>;
    companies: { name: string | null; online: number; drivers: number; needed: number; short: number }[];
    pickup_wait_minutes: number | null;
    orders_per_driver: number | null;
    busy_fee: { name: string; type: string; value: number; currency: string } | null;
    auto?: Record<string, { state: "offered" | "retry" | "yours"; driver: string | null; until: string | null }>;
    heat?: { lat: number; lng: number; orders: number }[];
  };
  const extras = await api<Extras>(`/admin/live-operations/extras${filters.city ? `?city=${encodeURIComponent(filters.city)}` : ""}`)
    .then((e) => (e && Array.isArray(e.companies) && e.nearest ? e : null), () => null);
  const show = filters.show === "drivers" || filters.show === "orders" || filters.show === "heat" ? filters.show : "all";
  const pickedDriver = drivers.find((d) => d.driver_id === filters.driver) ?? null;
  const pickedOrder = pickedDriver ? (board.orders.find((o) => o.driver?.id === pickedDriver.driver_id) ?? null) : null;
  const reveal = mayRevealPhone((await currentUser())?.permissions ?? null);
  const waitingOrders = board.orders.filter((o) => o.stage_group === "waiting");
  const counts = {
    free: drivers.filter((d) => d.live_deliveries === 0).length,
    delivering: board.orders.filter((o) => o.stage_group === "to_customer").length,
    restaurant: board.orders.filter((o) => o.stage_group === "to_restaurant").length,
    problem: board.counts.late,
  };
  const PANEL = "rounded-2xl border bg-surface";

  return (
    <>
      <PageHeader title={t("hub.liveMap")} description={t("lmap.designDesc")} />

      <div className="grid gap-3.5 xl:grid-cols-[minmax(0,1fr)_340px]">
        <section aria-label={t("lmap.mapTitle")} className={`${PANEL} relative overflow-hidden`}>
          {/* The city map always shows, as in the design, even with nobody on it. */}
          {board.orders.length === 0 && drivers.length === 0 && (
            <p className="pointer-events-none absolute bottom-20 left-1/2 z-[500] m-0 -translate-x-1/2 rounded-full bg-surface/95 px-3.5 py-1.5 text-[12.5px] font-semibold text-ink-muted shadow-sm">
              {t("lmap.nothingToDraw")}
            </p>
          )}
          <figure className="m-0 [&_[data-testid=live-map]]:h-[calc(100vh-14rem)] [&_[data-testid=live-map]]:min-h-[30rem]">
              <LiveMapView
                tileUrl={tiles.tileUrl}
                attribution={tiles.attribution}
                centre={centreOf(board.orders, drivers)}
                fitKey={`${filters.city ?? "all"}-${show}`}
                label={t("lmap.mapTitle")}
                heat={show === "heat" ? (extras?.heat ?? []) : []}
                orders={
                  show === "drivers" || show === "heat"
                    ? []
                    : board.orders.map((o) => ({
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
                      }))
                }
                drivers={
                  show === "orders" || show === "heat"
                    ? []
                    : drivers.flatMap((d) =>
                        d.location
                          ? [
                              {
                                id: d.driver_id,
                                name: d.name ?? "",
                                at: { lat: d.location.lat, lng: d.location.lng },
                                busy: d.live_deliveries > 0,
                                fresh: d.location.is_fresh,
                                label: !d.location.is_fresh ? t("lmap.legendStale") : d.live_deliveries > 0 ? t("lmap.busy") : t("lmap.free"),
                                href: keep({ driver: d.driver_id, order: undefined }),
                                selected: d.driver_id === pickedDriver?.driver_id,
                              },
                            ]
                          : [],
                      )
                }
              />
          </figure>

          {/* What the dots are, with how many of each. */}
          <ul className="absolute left-[58px] top-3.5 z-[500] m-0 flex list-none flex-wrap gap-3 rounded-xl bg-[var(--kit-field)] px-3 py-2 text-xs font-bold shadow-md">
            {(
              [
                ["lmap.legendFreeN", counts.free, "bg-[#2da44e]"],
                ["lmap.legendDeliveringN", counts.delivering, "bg-[#ff9930]"],
                ["lmap.legendRestaurantN", counts.restaurant, "bg-[#2f6fc4]"],
                ["lmap.legendProblemN", counts.problem, "bg-[#b3261e]"],
              ] as const
            ).map(([key, n, dot]) => (
              <li key={key} className="inline-flex items-center gap-1.5">
                <span aria-hidden="true" className={`h-2 w-2 rounded-full ${dot}`} />
                {t(key, { count: n })}
              </li>
            ))}
          </ul>
          <nav className="tl-seg is-dark absolute right-3.5 top-3.5 z-[500] !bg-[var(--kit-field)] shadow-md [&>a]:!px-3 [&>a]:!py-1.5 [&>a]:!text-[13px]" aria-label={t("lmap.whatToShow")}>
            {(["all", "drivers", "orders", "heat"] as const).map((v) => (
              <Link key={v} href={keep({ show: v === "all" ? undefined : v })} aria-current={show === v ? "page" : undefined}>
                {t(`lmap.show_${v}`)}
              </Link>
            ))}
          </nav>

          {/* The figures along the bottom of the map. */}
          <dl className="absolute bottom-3.5 left-3.5 z-[500] m-0 flex flex-wrap gap-2">
            {(
              [
                ["lmap.liveOrders", String(board.counts.active)],
                ["lmap.pickupWait", extras?.pickup_wait_minutes != null ? t("home.minutes", { minutes: extras.pickup_wait_minutes }) : "—"],
                ["lmap.ordersPerDriver", extras?.orders_per_driver != null ? extras.orders_per_driver.toLocaleString(locale === "en" ? "en-GB" : "fr-FR") : "—"],
                ["lmap.busyFee", extras?.busy_fee ? extras.busy_fee.name : t("lmap.noBusyFee")],
              ] as const
            ).map(([key, value]) => (
              <div key={key} className="flex flex-col rounded-xl bg-[var(--kit-field)] px-3.5 py-2 shadow-md">
                <dt className="order-1 text-[11px] font-semibold text-ink-muted">{t(key)}</dt>
                <dd className="order-2 m-0 text-lg font-extrabold tabular-nums">{value}</dd>
              </div>
            ))}
          </dl>

          {pickedDriver && !selected && (
            <div className="absolute bottom-24 left-1/2 z-[500] w-[min(340px,calc(100%-2rem))] -translate-x-1/2 rounded-2xl border bg-[var(--kit-field)] p-4 shadow-xl" data-testid="driver-card">
              <div className="flex items-start gap-3">
                <span aria-hidden="true" className="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-[var(--k-info-bg)] text-xs font-extrabold text-[var(--k-info-text)]">
                  {initials(pickedDriver.name ?? "?")}
                </span>
                <div className="min-w-0 flex-1">
                  <p className="m-0 truncate text-sm font-extrabold">{pickedDriver.name ?? "—"}</p>
                  <p className="m-0 text-xs text-ink-muted">
                    {pickedDriver.vehicle_type ? codeLabel(t, "vehicle", pickedDriver.vehicle_type) : "—"}
                  </p>
                </div>
                {pickedOrder?.late ? (
                  <span className="inline-flex items-center gap-1 rounded-full bg-[var(--k-bad-bg)] px-2.5 py-[3px] text-xs font-bold text-[var(--k-bad-text)]">{t("lmap.lateTag")}</span>
                ) : (
                  <span className={`inline-flex items-center gap-1 rounded-full px-2.5 py-[3px] text-xs font-bold ${pickedDriver.live_deliveries > 0 ? "bg-[var(--k-info-bg)] text-[var(--k-info-text)]" : "bg-[var(--k-good-bg)] text-[var(--k-good-text)]"}`}>
                    {pickedDriver.live_deliveries > 0 ? t("lmap.busy") : t("lmap.free")}
                  </span>
                )}
              </div>
              <p className="m-0 mt-2 text-xs text-ink-muted">
                {[
                  pickedOrder?.order_reference ?? null,
                  pickedDriver.location ? t("lmap.seenAgo", { duration: waitLength(pickedDriver.location.age_seconds / 60, locale) }) : t("lmap.noPosition"),
                ]
                  .filter(Boolean)
                  .join(" · ")}
              </p>
              <div className="mt-3 flex flex-wrap gap-2">
                <Popover label={t("lmap.call")} width="w-72" align="left" buttonClassName="tl-btn-quiet !h-9 !rounded-[10px]" button={t("lmap.call")}>
                  <div className="space-y-2 p-2 text-[13px]">
                    <p className="m-0 font-bold">{pickedDriver.name}</p>
                    <RevealPhone masked={null} target="driver" id={pickedDriver.driver_id} allowed={reveal} />
                  </div>
                </Popover>
                {pickedOrder && (
                  <Link href={`/deliveries/${pickedOrder.delivery_id}#actions`} className="inline-flex h-9 items-center rounded-[10px] bg-[var(--kit-dark)] px-3.5 text-[13px] font-bold text-white hover:opacity-90">
                    {t("lmap.reassign")}
                  </Link>
                )}
                <Link href={keep({ driver: undefined })} className="ml-auto inline-flex h-9 items-center text-[13px] font-bold text-ink-muted hover:text-ink">
                  {t("lmap.closeCard")}
                </Link>
              </div>
            </div>
          )}
          {selected && (
            <div className="absolute bottom-24 left-1/2 z-[500] w-[min(360px,calc(100%-2rem))] -translate-x-1/2">
              <SelectedOrder order={selected} freeDrivers={freeDrivers} locale={locale} />
            </div>
          )}
          {board.driver_positions_hidden && <p className="absolute bottom-1 right-3 z-[500] m-0 text-[11px] text-amber-800">{t("lmap.positionsHidden")}</p>}
        </section>

        <div className="flex min-w-0 flex-col gap-3.5">
          <section className={`${PANEL} p-[18px]`} aria-labelledby="lmap-waiting">
            <div className="mb-2 flex items-center">
              <h2 id="lmap-waiting" className="m-0 flex-1 text-base font-extrabold">
                {t("lmap.waitingTitle")}
              </h2>
              {waitingOrders.length > 0 && (
                <span className="inline-flex items-center gap-1.5 rounded-full bg-[var(--k-bad-bg)] px-2.5 py-[3px] text-xs font-bold text-[var(--k-bad-text)]">
                  <span aria-hidden="true" className="h-1.5 w-1.5 rounded-full bg-current" />
                  {waitingOrders.length}
                </span>
              )}
            </div>
            {waitingOrders.length === 0 ? (
              <p className="m-0 text-[13px] text-ink-muted">{t("lmap.nobodyWaiting")}</p>
            ) : (
              <ul className="m-0 list-none space-y-2.5 p-0">
                {waitingOrders.slice(0, 6).map((o) => {
                  const minutes = o.placed_at ? Math.max(0, Math.round((Date.parse(board.generated_at) - Date.parse(o.placed_at)) / 60000)) : null;
                  return (
                    <li key={o.delivery_id} className="rounded-[14px] border border-[var(--kit-field-line)] bg-[var(--kit-field)] p-3.5">
                      <div className="flex items-center gap-2">
                        <Link href={keep({ order: o.delivery_id })} className="flex-1 text-[15px] font-extrabold hover:underline">
                          {o.order_reference}
                        </Link>
                        {minutes !== null && (
                          <span className={`inline-flex items-center gap-1.5 rounded-full px-2 py-[2px] text-xs font-bold ${o.late ? "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]" : "bg-[var(--k-warn-bg)] text-[var(--k-warn-text)]"}`}>
                            <span aria-hidden="true" className="h-1.5 w-1.5 rounded-full bg-current" />
                            {t("lmap.waitingFor", { duration: waitLength(minutes, locale) })}
                          </span>
                        )}
                      </div>
                      <p className="m-0 mt-1 text-xs text-ink-muted">
                        {o.restaurant} → {o.dropoff.area}
                      </p>
                      <div className="mt-2.5 flex flex-wrap gap-2">
                        {(extras?.nearest[o.delivery_id] ?? []).map((d) => (
                          <Popover
                            key={d.driver_id}
                            label={t("lmap.offerTo", { name: d.name })}
                            width="w-72"
                            buttonClassName="tl-btn-quiet !h-8 !rounded-[10px] !text-xs"
                            button={`${d.name} · ${t("lmap.km", { km: d.km.toLocaleString(locale === "en" ? "en-GB" : "fr-FR") })}`}
                          >
                            <ActionForm action={offerToDriver} submitLabel={t("lmap.offer")} className="grid gap-2 p-1 text-sm">
                              <input type="hidden" name="delivery" value={o.delivery_id} />
                              <input type="hidden" name="driver_id" value={d.driver_id} />
                              <p className="m-0 text-xs text-ink-muted">{t("lmap.offerExplain")}</p>
                              <Field label={t("lmap.reason")} name="reason" required />
                            </ActionForm>
                          </Popover>
                        ))}
                        {(extras?.nearest[o.delivery_id] ?? []).length === 0 && <span className="text-xs text-ink-muted">{t("lmap.noFreeDriverNear")}</span>}
                        <AutoAssign auto={extras?.auto?.[o.delivery_id] ?? null} locale={locale} />
                      </div>
                    </li>
                  );
                })}
              </ul>
            )}
          </section>

          <section className={`${PANEL} p-[18px]`} aria-labelledby="lmap-companies">
            <div className="mb-1 flex items-center">
              <h2 id="lmap-companies" className="m-0 flex-1 text-base font-extrabold">
                {t("lmap.companiesTitle")}
              </h2>
              <Link href="/fleets" className="text-xs font-bold hover:underline">
                {t("lmap.allCompanies")}
              </Link>
            </div>
            <ul className="m-0 list-none p-0 text-[13px]">
              {(extras?.companies ?? []).map((c) => (
                <li key={c.name ?? "own"} className="flex items-center gap-3 border-t border-[var(--kit-row)] py-2.5 first:border-t-0">
                  <span className="min-w-0 flex-1 truncate font-bold">{c.name ?? t("lmap.tastylifeOwn")}</span>
                  <span className="text-ink-muted tabular-nums">{t("lmap.onlineOf", { online: c.online, total: c.drivers })}</span>
                  <span className={`inline-flex items-center gap-1.5 rounded-full px-2 py-[2px] text-xs font-bold ${c.short > 0 ? "bg-[var(--k-bad-bg)] text-[var(--k-bad-text)]" : "bg-[var(--k-good-bg)] text-[var(--k-good-text)]"}`}>
                    <span aria-hidden="true" className="h-1.5 w-1.5 rounded-full bg-current" />
                    {c.short > 0 ? t("lmap.short", { count: c.short }) : t("lmap.ok")}
                  </span>
                </li>
              ))}
            </ul>
          </section>

          <details className={`${PANEL} p-[18px]`} open={Boolean(filters.city || filters.stage || filters.late || filters.vehicle)}>
            <summary className="cursor-pointer text-[13px] font-extrabold">{t("lmap.filters")}</summary>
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
                    {STAGES.map((st) => (
                      <option key={st} value={st}>
                        {st === "" ? t("lmap.allStages") : t(`lmap.stage_${st}`)}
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
                <label className="flex min-h-9 items-center gap-2 text-sm">
                  <input type="checkbox" name="late" value="1" defaultChecked={filters.late === "1"} /> {t("lmap.lateOnly")}
                </label>
              </FilterBar>
            </div>
          </details>
        </div>
      </div>

      <section className={`${PANEL} overflow-hidden`} aria-labelledby="lmap-orders">
        <h2 id="lmap-orders" className="m-0 px-[18px] pt-4 text-base font-extrabold">
          {t("lmap.ordersTitle")}
        </h2>
        {board.orders.length === 0 ? (
          <p className="m-0 px-[18px] py-6 text-[13px] text-ink-muted">{t("lmap.noOrders")}</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full min-w-[760px] border-collapse text-[13px]">
              <thead>
                <tr className="text-left text-xs font-semibold text-ink-muted">
                  <th className="px-[18px] py-3 font-semibold">{t("lmap.order")}</th>
                  <th className="px-3 py-3 font-semibold">{t("lmap.stage")}</th>
                  <th className="px-3 py-3 font-semibold">{t("lmap.driver")}</th>
                  <th className="px-3 py-3 font-semibold">{t("lmap.arrival")}</th>
                  <th className="px-[18px] py-3" />
                </tr>
              </thead>
              <tbody>
                {board.orders.map((o) => (
                  <tr key={o.delivery_id} className="border-t border-[var(--kit-row)] align-top">
                    <td className="px-[18px] py-2.5">
                      <span className="font-extrabold">{o.order_reference}</span>
                      <span className="block text-xs text-ink-muted">
                        {o.restaurant} → {o.dropoff.area}
                      </span>
                    </td>
                    <td className="px-3 py-2.5">
                      {t(`lmap.stage_${o.stage_group === "other" ? "waiting" : o.stage_group}`)}
                      {o.late && (
                        <span className="mt-1 block w-fit rounded-full bg-[var(--k-bad-bg)] px-2 py-[2px] text-xs font-bold text-[var(--k-bad-text)]">
                          {t(`lmap.late_${o.late_reason ?? "stuck"}`, { duration: waitLength(o.minutes_late, locale) })}
                        </span>
                      )}
                    </td>
                    <td className="px-3 py-2.5">{o.driver?.name ?? <span className="text-ink-muted">{t("lmap.noDriver")}</span>}</td>
                    <td className="px-3 py-2.5 text-ink-muted">
                      {o.dropoff_eta_at ? shortTime(o.dropoff_eta_at, locale) : "—"}
                      {o.placed_at && <span className="block text-xs">{t("lmap.placed", { ago: ago(o.placed_at, locale) })}</span>}
                    </td>
                    <td className="px-[18px] py-2.5 text-right text-xs font-bold">
                      <Link href={keep({ order: o.delivery_id })} className="hover:underline">
                        {t("lmap.select")}
                      </Link>
                      <Link href={`/deliveries/${o.delivery_id}`} className="ml-3 hover:underline">
                        {t("lmap.reassignOrCancel")}
                      </Link>
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        {board.truncated && <p className="m-0 px-[18px] pb-3 text-xs text-amber-800">{t("lmap.truncated")}</p>}
      </section>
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

/** What TastyLife does next by itself for an order waiting for a driver. */
async function AutoAssign({ auto, locale }: { auto: { state: "offered" | "retry" | "yours"; driver: string | null; until: string | null } | null; locale: Locale }) {
  if (!auto) return null;
  const t = await getT();
  const left = auto.until ? Math.max(0, (new Date(auto.until).getTime() - serverNow()) / 60000) : 0;
  const text =
    auto.state === "offered"
      ? t("lmap.offeredTo", { name: auto.driver ?? "—", duration: waitLength(left, locale) })
      : auto.state === "retry"
        ? left < 1
          ? t("lmap.autoSoon")
          : t("lmap.autoIn", { duration: waitLength(left, locale) })
        : t("lmap.autoStopped");
  return (
    <span className={`inline-flex h-8 items-center rounded-[10px] border px-2.5 text-xs font-bold ${auto.state === "yours" ? "border-[var(--k-bad-text)] text-[var(--k-bad-text)]" : "border-[var(--kit-field-line)]"}`}>
      {text}
    </span>
  );
}

/** The time on the server, once per request (not during render of client parts). */
function serverNow(): number {
  return Date.now();
}
