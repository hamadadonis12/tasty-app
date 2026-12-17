"use client";

import { useCallback, useEffect, useMemo, useState } from "react";

import { deliveryDetail, messageDrivers, refreshLive, releaseDelivery } from "@/lib/actions";
import { clock, initials, money } from "@/lib/format";
import { colourOf, deliveryOf, driversIn, type LiveTab } from "@/lib/live";
import type { MessageKey } from "@/lib/i18n/messages";
import type { DeliveryDetail, LiveDriver, LiveSnapshot, Me } from "@/lib/types";
import { useIntentKey } from "@/lib/intent-key";
import { ChatIcon, PhoneIcon, SearchIcon } from "./icons";
import { useT } from "./i18n";
import { LiveMap } from "./live-map";
import { Notice, ReasonForm, Sheet } from "./sheet";

const REFRESH_MS = 10_000;

type Props = { initial: LiveSnapshot | null; me: Me; tileUrl: string; attribution: string };

/**
 * The live page: the map fills the screen and three glass panels float over
 * it, as in the approved design. The header counts the fleet; the left panel
 * lists drivers by what they are doing; the right one shows the chosen
 * driver's order and what needs someone now. Refreshed every ten seconds
 * while the tab is visible.
 */
export function LiveBoard({ initial, me, tileUrl, attribution }: Props) {
  const t = useT();
  const tz = me.city.timezone ?? "Africa/Kinshasa";
  const [snapshot, setSnapshot] = useState<LiveSnapshot | null>(initial);
  const [stale, setStale] = useState(initial === null);
  const [tab, setTab] = useState<LiveTab>("road");
  const [search, setSearch] = useState("");
  const [selected, setSelected] = useState<string | null>(() => initial?.drivers.find((d) => d.status === "delivering")?.driver_id ?? null);
  const [loaded, setLoaded] = useState<{ id: string; detail: DeliveryDetail | null } | null>(null);
  const [messageTo, setMessageTo] = useState<LiveDriver | "all" | null>(null);
  const [handBack, setHandBack] = useState(false);
  const [now, setNow] = useState(() => new Date().toISOString());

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

  const list = useMemo(() => (snapshot ? driversIn(snapshot, tab, search) : []), [snapshot, tab, search]);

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
  const tabCount = (which: LiveTab) => driversIn(snapshot, which, "").length;
  const liveDelivery = selectedDriver ? deliveryOf(snapshot, selectedDriver) : undefined;

  return (
    <div className="live">
      <LiveMap
        snapshot={snapshot}
        selectedDriverId={selected}
        onSelect={choose}
        tileUrl={tileUrl}
        attribution={attribution}
        padding={{ left: 360, right: 380, top: 110, bottom: 60 }}
      />

      {/* The panels float over the map; the map stays usable between them. */}
      <div className="pointer-events-none absolute inset-5 z-[500] flex flex-col gap-3">
        {/* Header: the fleet at a glance. */}
        <header className="glass pointer-events-auto flex flex-wrap items-center gap-x-6 gap-y-3 px-[18px] py-3.5">
          <div className="flex items-baseline gap-3">
            <h1 className="display m-0 text-[26px] text-strong">{t("live.title")}</h1>
            <span className="num text-[13px] text-ink-2">
              {me.city.name} {clock(now, tz)}
            </span>
          </div>
          <div className="num flex flex-wrap gap-x-5 gap-y-1 text-[13px] text-ink-2">
            <Kpi value={counts.online} label={t("live.online")} />
            <Kpi value={counts.delivering} label={t("live.delivering")} />
            <Kpi value={counts.idle} label={t("live.idle")} colour={counts.idle > 0 ? "var(--amber)" : undefined} />
            <Kpi value={counts.late} label={t("live.late")} colour={counts.late > 0 ? "var(--tomato)" : undefined} />
            <Kpi value={counts.on_time_percent === null ? "–" : `${counts.on_time_percent}%`} label={t("live.onTime")} />
          </div>
          <div className="ml-auto flex flex-wrap gap-2.5">
            <label className="flex h-[38px] w-[200px] items-center gap-2 rounded-[10px] border border-line bg-map px-3 text-ink-3">
              <SearchIcon />
              <input
                aria-label={t("live.search")}
                placeholder={t("live.searchPlaceholder")}
                value={search}
                onChange={(e) => setSearch(e.target.value)}
                className="w-full border-0 bg-transparent text-[13px] text-ink outline-none"
              />
            </label>
            <button type="button" className="btn btn-primary h-[38px]" onClick={() => setMessageTo("all")} disabled={counts.drivers === 0}>
              {t("live.message")}
            </button>
          </div>
        </header>

        <div className="flex min-h-0 flex-1 justify-between gap-3">
          {/* Left: the drivers, by what they are doing. */}
          <section aria-label={t("live.listLabel")} className="glass pointer-events-auto flex w-[320px] flex-col overflow-hidden max-md:hidden">
            <div role="tablist" className="flex gap-1 px-3 pt-3">
              <TabButton selected={tab === "road"} onClick={() => setTab("road")} label={t("live.tabRoad")} count={tabCount("road")} colour="var(--saffron)" />
              <TabButton selected={tab === "free"} onClick={() => setTab("free")} label={t("live.tabFree")} count={tabCount("free")} colour="var(--mint)" />
              <TabButton selected={tab === "idle"} onClick={() => setTab("idle")} label={t("live.tabIdle")} count={tabCount("idle")} colour="var(--amber)" />
              <TabButton selected={tab === "off"} onClick={() => setTab("off")} label={t("live.tabOff")} count={tabCount("off")} />
            </div>
            <div className="flex flex-col gap-0.5 overflow-auto px-2 pt-2 pb-3">
              {snapshot.drivers.length === 0 ? (
                <p className="m-3 text-[13px] leading-relaxed text-ink-2">{t("live.noDrivers")}</p>
              ) : list.length === 0 ? (
                <p className="m-3 text-[13px] text-ink-3">{t("live.emptyList")}</p>
              ) : (
                list.map((driver) => (
                  <DriverCard key={driver.driver_id} driver={driver} snapshot={snapshot} selected={driver.driver_id === selected} onSelect={choose} />
                ))
              )}
            </div>
          </section>

          {/* Right: the chosen driver's order, then what needs someone now. */}
          <div className="pointer-events-auto flex w-[340px] flex-col gap-3 overflow-auto max-md:hidden">
            <section aria-label={t("live.order", { reference: "", area: "" })} className="glass flex flex-col gap-4 p-5">
              {selectedDriver === null ? (
                <p className="m-0 text-[13px] text-ink-2">{t("live.selectHint")}</p>
              ) : (
                <SelectedDriver
                  driver={selectedDriver}
                  delivery={liveDelivery}
                  detail={detail}
                  tz={tz}
                  onMessage={() => setMessageTo(selectedDriver)}
                  onHandBack={() => setHandBack(true)}
                />
              )}
            </section>

            <section aria-label={t("live.needsYou")} className="glass p-5">
              <h2 className="display m-0 mb-3 text-[15px] text-strong">{t("live.needsYou")}</h2>
              {snapshot.alerts.length === 0 ? (
                <p className="m-0 text-[13px] text-ink-3">{t("live.allGood")}</p>
              ) : (
                <ul className="m-0 flex list-none flex-col gap-1 p-0">
                  {snapshot.alerts.map((alert, i) => (
                    <li key={`${alert.kind}-${alert.driver_id}-${i}`}>
                      <button
                        type="button"
                        onClick={() => alert.driver_id && choose(alert.driver_id)}
                        className="flex w-full items-center gap-2.5 rounded-[10px] border-0 bg-transparent px-2 py-2 text-left text-[13px] text-ink hover:bg-hover"
                      >
                        <span className="dot" style={{ background: alert.kind === "late" || alert.kind === "cash_limit" ? "var(--tomato)" : "var(--amber)" }} />
                        <span className="flex-1">{alertText(t, alert.kind, alert.name ?? "", alert.minutes)}</span>
                      </button>
                    </li>
                  ))}
                </ul>
              )}
            </section>
          </div>
        </div>
      </div>

      {/* Legend and freshness. */}
      <div className="glass num absolute bottom-5 left-1/2 z-[500] flex -translate-x-1/2 flex-wrap items-center gap-4 px-4 py-2 text-xs text-ink-2 max-md:hidden">
        <Legend colour="#FF9930" label={t("live.legendDelivering")} />
        <Legend colour="#4CC9A0" label={t("live.legendFree")} />
        <Legend colour="#F5A524" label={t("live.legendIdle")} />
        <Legend colour="#F2545B" label={t("live.legendLate")} />
        <span className={stale ? "text-amber" : "text-ink-3"} role="status">
          {stale ? t("live.stale") : t("live.updated", { time: clock(snapshot.generated_at, tz) })}
        </span>
      </div>

      <MessageSheet target={messageTo} onClose={() => setMessageTo(null)} />

      <Sheet open={handBack} title={t("live.handBackTitle")} intro={t("live.handBackIntro")} onClose={() => setHandBack(false)}>
        {liveDelivery && <HandBackForm deliveryId={liveDelivery.delivery_id} onDone={async () => setSnapshot((await refreshLive()) ?? snapshot)} />}
      </Sheet>
    </div>
  );
}

function Kpi({ value, label, colour }: { value: number | string; label: string; colour?: string }) {
  return (
    <span>
      <b className="display mr-1.5 text-[18px]" style={{ color: colour ?? "var(--strong)" }}>
        {value}
      </b>
      {label}
    </span>
  );
}

function TabButton({ selected, onClick, label, count, colour }: { selected: boolean; onClick: () => void; label: string; count: number; colour?: string }) {
  return (
    <button type="button" role="tab" aria-selected={selected} className="tab px-1 text-[12.5px]" onClick={onClick}>
      {label} <span style={{ color: colour ?? "var(--ink-3)" }}>{count}</span>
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

function DriverCard({
  driver,
  snapshot,
  selected,
  onSelect,
}: {
  driver: LiveDriver;
  snapshot: LiveSnapshot;
  selected: boolean;
  onSelect: (id: string) => void;
}) {
  const t = useT();
  const delivery = deliveryOf(snapshot, driver);
  const colour = colourOf(driver, delivery);
  const task = taskText(t, driver, delivery);

  return (
    <button
      type="button"
      onClick={() => onSelect(driver.driver_id)}
      aria-pressed={selected}
      className="flex w-full flex-col gap-2 rounded-xl border p-3 text-left"
      style={{ background: selected ? "var(--current)" : "transparent", borderColor: selected ? "var(--line-strong)" : "transparent" }}
    >
      <span className="flex w-full items-center gap-2.5">
        <span className="avatar" style={{ boxShadow: `0 0 0 2px ${colour}` }}>
          {initials(driver.name)}
        </span>
        <span className="min-w-0 flex-1">
          <span className="block truncate text-[14px] font-semibold text-strong">{driver.name}</span>
          <span className="block truncate text-xs text-ink-2">{task}</span>
        </span>
        {delivery && delivery.eta_minutes !== null && (
          <span className="num text-right">
            <span className="display block text-[15px]" style={{ color: delivery.late ? "var(--tomato)" : "var(--strong)" }}>
              {delivery.late ? `+${delivery.minutes_late}` : delivery.eta_minutes} min
            </span>
            <span className="block text-[11px] text-ink-3">{delivery.late ? t("live.lateLabel") : t("live.etaLabel")}</span>
          </span>
        )}
      </span>
      {delivery && (
        <span className="grid w-full grid-cols-4 gap-[3px]" aria-hidden="true">
          {[1, 2, 3, 4].map((step) => (
            <span
              key={step}
              className="h-[3px] rounded-sm"
              style={{ background: step < delivery.step ? "#4CC9A0" : step === delivery.step ? colour : "var(--line)" }}
            />
          ))}
        </span>
      )}
    </button>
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
