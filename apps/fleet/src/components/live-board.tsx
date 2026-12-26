"use client";

import { useCallback, useEffect, useState } from "react";
import { useSearchParams } from "next/navigation";

import { deliveryDetail, messageDrivers, refreshLive, releaseDelivery } from "@/lib/actions";
import { clock, initials, money } from "@/lib/format";
import { colourOf, deliveryOf } from "@/lib/live";
import type { MessageKey } from "@/lib/i18n/messages";
import type { DeliveryDetail, LiveDriver, LiveSnapshot, Me } from "@/lib/types";
import { useIntentKey } from "@/lib/intent-key";
import { ChatIcon, PhoneIcon, SearchIcon } from "./icons";
import { Avatar, Kpi, PageHead, Pill } from "./kit";
import { useT } from "./i18n";
import { LiveMap } from "./live-map";
import { Notice, ReasonForm, Sheet } from "./sheet";

const REFRESH_MS = 10_000;

type Props = { initial: LiveSnapshot | null; me: Me; tileUrl: string; attribution: string };

/**
 * The live board of the approved design (Dec 2026): four figure cards, the
 * map with "Needs you" over it, and the drivers on shift beside it ("List
 * only" hides the map). Choosing a driver opens their order with Call,
 * Message and Hand back. Refreshed every ten seconds while the tab is visible.
 */
export function LiveBoard({ initial, me, tileUrl, attribution }: Props) {
  const t = useT();
  const tz = me.city.timezone ?? "Africa/Kinshasa";
  const [snapshot, setSnapshot] = useState<LiveSnapshot | null>(initial);
  const [stale, setStale] = useState(initial === null);
  const [view, setView] = useState<"map" | "list">("map");
  const [rightTab, setRightTab] = useState<"all" | "late" | "free">("all");
  const [detailOpen, setDetailOpen] = useState(false);
  const [search, setSearch] = useState("");
  const [selected, setSelected] = useState<string | null>(() => initial?.drivers.find((d) => d.status === "delivering")?.driver_id ?? null);
  const [loaded, setLoaded] = useState<{ id: string; detail: DeliveryDetail | null } | null>(null);
  const [messageTo, setMessageTo] = useState<LiveDriver | "all" | null>(null);
  const [handBack, setHandBack] = useState(false);
  const [, setNow] = useState(() => new Date().toISOString());
  const params = useSearchParams();
  const wanted = params.get("delivery");

  // From the top bar's search: open the driver carrying that order, once per address.
  const [seenWanted, setSeenWanted] = useState<string | null>(null);
  if (wanted !== seenWanted && snapshot !== null) {
    setSeenWanted(wanted);
    const driver = wanted === null ? undefined : snapshot.drivers.find((d) => d.delivery_id === wanted);
    if (driver) {
      setSelected(driver.driver_id);
      setDetailOpen(true);
    }
  }

  useEffect(() => {
    const tick = async () => {
      if (document.visibilityState !== "visible") return;
      const next = await refreshLive();
      setNow(new Date().toISOString());
      if (next === null) {
        setStale(true);
        return;
      }
      setStale(false);
      setSnapshot(next);
    };
    const timer = window.setInterval(tick, REFRESH_MS);
    return () => window.clearInterval(timer);
  }, []);

  const selectedDriver = snapshot?.drivers.find((d) => d.driver_id === selected) ?? null;
  const selectedDeliveryId = selectedDriver?.delivery_id ?? null;

  useEffect(() => {
    if (selectedDeliveryId === null) return;
    let alive = true;
    void deliveryDetail(selectedDeliveryId).then((d) => {
      if (alive) setLoaded({ id: selectedDeliveryId, detail: d });
    });
    return () => {
      alive = false;
    };
    // The timeline follows each refresh of the snapshot too.
  }, [selectedDeliveryId, snapshot?.generated_at]);

  const detail = loaded !== null && loaded.id === selectedDeliveryId ? loaded.detail : null;

  const choose = useCallback((driverId: string) => setSelected(driverId), []);


  if (snapshot === null) {
    return (
      <div className="live flex items-center justify-center">
        <div className="glass p-8 text-center">
          <p className="display m-0 text-xl">{t("common.loadFailed")}</p>
          <p className="text-sm text-ink-2">{t("live.stale")}</p>
        </div>
      </div>
    );
  }

  const counts = snapshot.counts;
  const liveDelivery = selectedDriver ? deliveryOf(snapshot, selectedDriver) : undefined;

  const extra = snapshot.extra ?? null;
  const late = snapshot.drivers.filter((d) => {
    const delivery = deliveryOf(snapshot, d);
    return (delivery?.late ?? false) || d.status === "idle";
  });
  const onShiftList = snapshot.drivers.filter((d) => ["free", "idle", "delivering"].includes(d.status));
  const rows = (rightTab === "late" ? late : rightTab === "free" ? onShiftList.filter((d) => d.status === "free") : onShiftList).filter(
    (d) => search === "" || (d.name ?? "").toLowerCase().includes(search.toLowerCase()) || (d.plate ?? "").toLowerCase().includes(search.toLowerCase()),
  );
  const atRestaurant = snapshot.drivers.filter((d) => deliveryOf(snapshot, d)?.step === 2).length;
  const lastWeek = extra?.delivered_last_week ?? null;
  const diff = lastWeek === null ? null : counts.delivered_today - lastWeek;

  return (
    <main className="main">
      <PageHead title={t("live.title")} intro={t("live.intro")}>
        <div className="seg" role="group" aria-label={t("live.view")}>
          <button type="button" aria-pressed={view === "map"} onClick={() => setView("map")}>
            {t("live.mapAndList")}
          </button>
          <button type="button" aria-pressed={view === "list"} onClick={() => setView("list")}>
            {t("live.listOnly")}
          </button>
        </div>
        <button type="button" className="btn-ink" onClick={() => setMessageTo("all")} disabled={counts.drivers === 0}>
          {t("live.message")}
        </button>
      </PageHead>

      <div className="kpis">
        <Kpi
          dark
          label={t("live.onlineNow")}
          value={extra && extra.planned_now > 0 ? t("live.xOfY", { x: counts.online, y: extra.planned_now }) : String(counts.online)}
          note={extra && extra.short_now > 0 ? t("live.shortForRush", { count: extra.short_now }) : extra && extra.planned_now > 0 ? t("live.allOnShift") : null}
          trend={extra && extra.short_now > 0 ? "down" : extra && extra.planned_now > 0 ? "up" : null}
        />
        <Kpi
          label={t("live.deliveriesToday")}
          value={String(counts.delivered_today)}
          note={diff === null ? null : diff === 0 ? t("live.sameAsLastWeek") : t(diff > 0 ? "live.moreThanLastWeek" : "live.fewerThanLastWeek", { count: Math.abs(diff) })}
          trend={diff === null || diff === 0 ? null : diff > 0 ? "up" : "down"}
          series={extra ? cumulative(extra.hourly_delivered) : undefined}
          colour="#FF9930"
        />
        <Kpi
          label={t("live.onTimeToday")}
          value={counts.on_time_percent === null ? "–" : `${counts.on_time_percent}%`}
          note={counts.late > 0 ? t("live.lateNow", { count: counts.late }) : counts.on_time_percent !== null ? t("live.noneLateNow") : null}
          trend={counts.late > 0 ? "down" : counts.on_time_percent !== null ? "up" : null}
          series={extra?.hourly_on_time}
        />
        <Kpi
          label={t("live.cashWithDrivers")}
          value={extra ? money(extra.cash.held_minor, extra.cash.currency) : "–"}
          note={extra ? (extra.cash.over_limit > 0 ? t("live.overLimit", { count: extra.cash.over_limit }) : t("live.driversHolding", { count: extra.cash.drivers })) : null}
          trend={extra && extra.cash.over_limit > 0 ? "down" : null}
        />
      </div>

      <div className={`grid min-h-0 gap-4 ${view === "map" ? "grid-cols-[minmax(0,1fr)_380px] max-lg:grid-cols-1" : "grid-cols-1"}`}>
        {view === "map" && (
          <section className="live live-card" aria-label={t("live.mapLabel")}>
            <LiveMap snapshot={snapshot} selectedDriverId={selected} onSelect={(id) => { choose(id); setDetailOpen(true); }} tileUrl={tileUrl} attribution={attribution} padding={{ left: 40, right: 40, top: 70, bottom: 200 }} />
            <div className="map-legend num" aria-hidden="true">
              <Legend colour="#2DA44E" label={t("live.legendFreeN", { count: counts.free })} />
              <Legend colour="#FF9930" label={t("live.legendDeliveringN", { count: counts.delivering - atRestaurant })} />
              <Legend colour="#1F4FD1" label={t("live.legendRestaurantN", { count: atRestaurant })} />
              <Legend colour="#B3261E" label={t("live.legendLateN", { count: late.length })} />
            </div>
            <NeedsYou alerts={snapshot.alerts} onPick={(id) => { choose(id); setDetailOpen(true); }} onMessage={(d) => setMessageTo(d)} drivers={snapshot.drivers} />
            <span className={`absolute right-3 bottom-[170px] z-[500] rounded-lg bg-[var(--kit-field)] px-2 py-1 text-[11px] ${stale ? "text-amber" : "text-ink-3"}`} role="status">
              {stale ? t("live.stale") : t("live.updated", { time: clock(snapshot.generated_at, tz) })}
            </span>
          </section>
        )}

        <section className="panel flex min-h-[520px] flex-col p-3" aria-label={t("live.onShift")}>
          <div className="flex flex-wrap items-center gap-2 px-1.5 pt-1 pb-2">
            <h2 className="panel-title flex-1">{t("live.onShift")}</h2>
            <div className="seg" role="tablist">
              <button type="button" role="tab" aria-selected={rightTab === "all"} onClick={() => setRightTab("all")}>
                {t("live.tabAll", { count: onShiftList.length })}
              </button>
              <button type="button" role="tab" aria-selected={rightTab === "late"} onClick={() => setRightTab("late")}>
                {t("live.tabLate", { count: late.length })}
              </button>
              <button type="button" role="tab" aria-selected={rightTab === "free"} onClick={() => setRightTab("free")}>
                {t("live.tabFreeN", { count: counts.free })}
              </button>
            </div>
          </div>
          {view === "list" && (
            <label className="field-box mx-1.5 mb-2">
              <SearchIcon />
              <input aria-label={t("live.search")} placeholder={t("live.searchPlaceholder")} value={search} onChange={(e) => setSearch(e.target.value)} />
            </label>
          )}
          <div className="flex flex-col gap-0.5 overflow-auto">
            {snapshot.drivers.length === 0 ? (
              <p className="m-3 text-[13px] leading-relaxed text-ink-2">{t("live.noDrivers")}</p>
            ) : rows.length === 0 ? (
              <p className="m-3 text-[13px] text-ink-3">{t("live.emptyList")}</p>
            ) : (
              rows.map((driver) => (
                <DriverRowItem
                  key={driver.driver_id}
                  driver={driver}
                  snapshot={snapshot}
                  selected={driver.driver_id === selected}
                  onSelect={(id) => {
                    choose(id);
                    setDetailOpen(true);
                  }}
                />
              ))
            )}
          </div>
          {view === "list" && snapshot.alerts.length > 0 && (
            <div className="mt-3 border-t border-[var(--kit-row)] pt-3">
              <NeedsYou alerts={snapshot.alerts} onPick={(id) => { choose(id); setDetailOpen(true); }} onMessage={(d) => setMessageTo(d)} drivers={snapshot.drivers} inline />
            </div>
          )}
        </section>
      </div>

      <Sheet open={detailOpen && selectedDriver !== null} title={selectedDriver?.name ?? ""} onClose={() => setDetailOpen(false)}>
        {selectedDriver && (
          <div className="flex flex-col gap-4">
            <SelectedDriver
              driver={selectedDriver}
              delivery={liveDelivery}
              detail={detail}
              tz={tz}
              onMessage={() => setMessageTo(selectedDriver)}
              onHandBack={() => setHandBack(true)}
            />
            <a className="btn-quiet h40" href={`/drivers/${selectedDriver.driver_id}`}>
              {t("live.openDriver")}
            </a>
          </div>
        )}
      </Sheet>

      <MessageSheet target={messageTo} onClose={() => setMessageTo(null)} />

      <Sheet open={handBack} title={t("live.handBackTitle")} intro={t("live.handBackIntro")} onClose={() => setHandBack(false)}>
        {liveDelivery && <HandBackForm deliveryId={liveDelivery.delivery_id} onDone={async () => setSnapshot((await refreshLive()) ?? snapshot)} />}
      </Sheet>
    </main>
  );
}

/** Deliveries so far today, hour by hour, for the card's line. */
function cumulative(values: number[]): number[] {
  let total = 0;
  return values.map((v) => (total += v));
}

/** "Needs you": late orders, cash over the limit, no signal, idle; each with the one thing to do. */
function NeedsYou({
  alerts,
  drivers,
  onPick,
  onMessage,
  inline = false,
}: {
  alerts: LiveSnapshot["alerts"];
  drivers: LiveDriver[];
  onPick: (id: string) => void;
  onMessage: (driver: LiveDriver) => void;
  inline?: boolean;
}) {
  const t = useT();
  if (alerts.length === 0 && !inline) {
    return (
      <div className="needs-you panel">
        <h2 className="panel-title text-[15px]">{t("live.needsYou")}</h2>
        <p className="m-0 mt-1 text-[13px] text-ink-3">{t("live.allGood")}</p>
      </div>
    );
  }
  return (
    <div className={inline ? "px-1.5" : "needs-you panel"}>
      <div className="mb-1 flex items-center gap-2">
        <h2 className="panel-title flex-1 text-[15px]">{t("live.needsYou")}</h2>
        {alerts.length > 0 && <span className="pill pill-red num">{alerts.length}</span>}
      </div>
      <ul className="m-0 flex max-h-[150px] list-none flex-col overflow-auto p-0">
        {alerts.slice(0, 6).map((alert, i) => {
          const driver = drivers.find((d) => d.driver_id === alert.driver_id) ?? null;
          return (
            <li key={`${alert.kind}-${alert.driver_id}-${i}`} className="flex items-center gap-3 border-t border-[var(--kit-row)] py-2 first:border-t-0">
              <span className={`pill ${alert.kind === "late" ? "pill-red" : alert.kind === "cash_limit" ? "pill-amber" : "pill-grey"}`}>{t(`alert.kind.${alert.kind}`)}</span>
              <button type="button" className="min-w-0 flex-1 cursor-pointer truncate border-0 bg-transparent p-0 text-left text-[13px] text-ink" onClick={() => alert.driver_id && onPick(alert.driver_id)}>
                {alertText(t, alert.kind, alert.name ?? "", alert.minutes)}
              </button>
              {driver && (
                <button type="button" className="btn-quiet" onClick={() => onMessage(driver)}>
                  {alert.kind === "cash_limit" ? t("live.askHandIn") : t("live.messageOne")}
                </button>
              )}
            </li>
          );
        })}
      </ul>
    </div>
  );
}

/** One driver in "Drivers on shift": what they do now, a status pill, cash held. */
function DriverRowItem({ driver, snapshot, selected, onSelect }: { driver: LiveDriver; snapshot: LiveSnapshot; selected: boolean; onSelect: (id: string) => void }) {
  const t = useT();
  const delivery = deliveryOf(snapshot, driver);
  const noSignal = driver.location !== null && !driver.location.is_fresh;
  const [tone, label] = noSignal
    ? (["grey", t("live.pillNoSignal")] as const)
    : delivery?.late
      ? (["red", t("live.pillLate", { count: delivery.minutes_late })] as const)
      : delivery?.step === 2
        ? (["blue", t("live.pillAtRestaurant")] as const)
        : delivery
          ? (["amber", t("live.pillOnTime")] as const)
          : driver.status === "idle"
            ? (["grey", t("live.pillIdle", { count: driver.idle_minutes })] as const)
            : (["green", t("live.pillFree")] as const);
  const sub = delivery
    ? delivery.step === 2
      ? `${t("live.atRestaurant", { restaurant: delivery.restaurant ?? "" })} · ${delivery.order_reference ?? ""}`
      : `${t("live.deliveringRef", { reference: delivery.order_reference ?? "" })}`
    : taskText(t, driver, undefined);

  return (
    <button
      type="button"
      onClick={() => onSelect(driver.driver_id)}
      aria-pressed={selected}
      className="flex w-full cursor-pointer items-center gap-3 rounded-[14px] border-0 px-3 py-2.5 text-left"
      style={{ background: selected || delivery?.late ? "rgba(255,153,48,0.10)" : "transparent" }}
    >
      <Avatar name={driver.name} />
      <span className="min-w-0 flex-1">
        <span className="block truncate text-[13px] font-bold text-strong">{driver.name}</span>
        <span className="block truncate text-[12px] text-[var(--kit-muted)]">{sub}</span>
      </span>
      <span className="flex flex-col items-end gap-1">
        <Pill tone={tone}>{label}</Pill>
        {delivery && delivery.cash_to_collect_minor > 0 && <span className="num text-[11px] text-[var(--kit-muted)]">{t("live.cashShort", { amount: money(delivery.cash_to_collect_minor, delivery.currency) })}</span>}
      </span>
    </button>
  );
}

function Legend({ colour, label }: { colour: string; label: string }) {
  return (
    <span className="inline-flex items-center gap-1.5">
      <span className="dot" style={{ background: colour }} />
      {label}
    </span>
  );
}

function taskText(t: ReturnType<typeof useT>, driver: LiveDriver, delivery: ReturnType<typeof deliveryOf>): string {
  if (delivery) {
    const restaurant = delivery.restaurant ?? "";
    const area = delivery.dropoff.area ?? "";
    if (delivery.step === 1) return t("live.toRestaurant", { restaurant });
    if (delivery.step === 2) return t("live.atRestaurant", { restaurant });
    if (delivery.step === 3) return t("live.toCustomer", { area });
    return t("live.arrived", { area });
  }
  switch (driver.status) {
    case "free":
      return t("live.freeFor");
    case "idle":
      return t("live.idleFor", { count: driver.idle_minutes });
    case "paused":
      return t("live.paused");
    case "not_approved":
      return t("live.notApproved");
    default:
      return t("live.offline");
  }
}

function alertText(t: ReturnType<typeof useT>, kind: string, name: string, minutes: number): string {
  switch (kind) {
    case "late":
      return t("live.alertLate", { name, count: minutes });
    case "idle":
      return t("live.alertIdle", { name, count: minutes });
    case "no_signal":
      return t("live.alertSignal", { name, count: minutes });
    default:
      return t("live.alertCash", { name });
  }
}

function SelectedDriver({
  driver,
  delivery,
  detail,
  tz,
  onMessage,
  onHandBack,
}: {
  driver: LiveDriver;
  delivery: ReturnType<typeof deliveryOf>;
  detail: DeliveryDetail | null;
  tz: string;
  onMessage: () => void;
  onHandBack: () => void;
}) {
  const t = useT();
  const vehicle = driver.vehicle_type ? t(`drivers.vehicle.${driver.vehicle_type}` as MessageKey) : "";
  const phone = detail?.driver.phone ?? null;

  return (
    <>
      <div className="flex items-center gap-3">
        <div className="avatar h-[46px] w-[46px] bg-avatar text-[14px]" style={{ boxShadow: `0 0 0 2px ${colourOf(driver, delivery)}` }}>
          {initials(driver.name)}
        </div>
        <div className="min-w-0 flex-1">
          <div className="display truncate text-[18px] text-strong">{driver.name}</div>
          <div className="truncate text-[13px] text-ink-2">{[vehicle, driver.plate].filter(Boolean).join(" ")}</div>
        </div>
      </div>

      {delivery ? (
        <>
          <div className="well flex items-end gap-2.5 p-3.5">
            <div className="min-w-0 flex-1">
              <div className="truncate text-xs text-ink-2">
                {t("live.order", { reference: delivery.order_reference ?? "", area: delivery.dropoff.area ?? "" })}
              </div>
              <div className="display num text-[30px] leading-tight" style={{ color: delivery.late ? "var(--tomato)" : "var(--saffron)" }}>
                {delivery.late ? `+${delivery.minutes_late}` : (delivery.eta_minutes ?? "–")} min
              </div>
              {delivery.eta_at && <div className="num text-xs text-ink-2">{t("live.arrives", { time: clock(delivery.eta_at, tz) })}</div>}
            </div>
            <span className={`badge ${delivery.late ? "badge-tomato" : "badge-mint"}`}>
              {delivery.late ? t("live.badgeLate", { count: delivery.minutes_late }) : t("live.badgeOnTime")}
            </span>
          </div>

          {detail && detail.timeline.length > 0 && (
            <ol className="num m-0 flex list-none flex-col gap-3 p-0 text-[13px]">
              {detail.timeline.map((step, i) => {
                const last = i === detail.timeline.length - 1;
                return (
                  <li key={`${step.stage}-${step.at}`} className="flex items-center gap-3">
                    <span
                      className="dot h-2.5 w-2.5"
                      style={{ background: last ? "var(--saffron)" : "var(--mint)", boxShadow: last ? "0 0 0 4px rgba(255,153,48,.2)" : undefined }}
                    />
                    <span className={`flex-1 ${last ? "font-semibold text-strong" : "text-ink-2"}`}>{t(`stage.${step.stage}` as MessageKey)}</span>
                    <span className="text-ink-3">{clock(step.at, tz)}</span>
                  </li>
                );
              })}
            </ol>
          )}

          <div className="num flex justify-between border-t border-line pt-3.5 text-[13px]">
            <span className="text-ink-2">{t("live.cash")}</span>
            <span className="font-semibold text-strong">
              {delivery.cash_to_collect_minor > 0 ? money(delivery.cash_to_collect_minor, delivery.currency) : t("live.noCash")}
            </span>
          </div>
        </>
      ) : (
        <p className="m-0 text-[13px] text-ink-2">{taskText(t, driver, undefined)}</p>
      )}

      <div className="grid grid-cols-3 gap-2">
        {phone ? (
          <a className="btn btn-primary px-2" href={`tel:${phone}`}>
            <PhoneIcon /> {t("live.call")}
          </a>
        ) : (
          <span className="btn btn-primary px-2 opacity-55" aria-disabled="true">
            <PhoneIcon /> {t("live.call")}
          </span>
        )}
        <button type="button" className="btn px-2" onClick={onMessage}>
          <ChatIcon /> {t("live.messageOne")}
        </button>
        <button type="button" className="btn px-2" onClick={onHandBack} disabled={!delivery?.can_release}>
          {t("live.handBack")}
        </button>
      </div>
    </>
  );
}

function HandBackForm({ deliveryId, onDone }: { deliveryId: string; onDone: () => Promise<void> }) {
  const t = useT();
  const intent = useIntentKey();

  return (
    <ReasonForm
      submitLabel={t("live.handBack")}
      onSubmit={async (reason) => {
        const result = await releaseDelivery(deliveryId, reason, intent.key(deliveryId));
        if (result.ok) {
          intent.done();
          await onDone();
        }
        return result;
      }}
    />
  );
}

function MessageSheet({ target, onClose }: { target: LiveDriver | "all" | null; onClose: () => void }) {
  const t = useT();
  const intent = useIntentKey();
  const [result, setResult] = useState<{ ok: boolean; message: string | null } | null>(null);
  const [pending, setPending] = useState(false);
  const title = target === null || target === "all" ? t("message.title") : t("message.titleOne", { name: target.name ?? "" });

  return (
    <Sheet
      open={target !== null}
      title={title}
      intro={t("message.intro")}
      onClose={() => {
        setResult(null);
        onClose();
      }}
    >
      <form
        className="flex flex-col gap-4"
        onSubmit={async (event) => {
          event.preventDefault();
          const text = String(new FormData(event.currentTarget).get("text") ?? "").trim();
          setPending(true);
          const ids = target !== null && target !== "all" ? [target.driver_id] : [];
          const answer = await messageDrivers(text, ids, intent.key(`${ids.join(",")}:${text}`));
          if (answer.ok) intent.done();
          setResult(answer);
          setPending(false);
        }}
      >
        <label className="field">
          {t("message.text")}
          <textarea name="text" className="input" required minLength={2} maxLength={300} />
        </label>
        <Notice result={result} />
        <button type="submit" className="btn btn-primary" disabled={pending}>
          {pending ? t("common.saving") : t("message.send")}
        </button>
      </form>
    </Sheet>
  );
}
