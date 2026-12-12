"use client";

import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { useCallback, useEffect, useRef, useState, useSyncExternalStore } from "react";

import { pendingOrders, type PendingOrder } from "@/lib/actions";
import { integrationAttention } from "@/lib/integration-actions";
import { ordersToRing, type PosAttention } from "@/lib/integration-types";
import {
  checkSoundAllowed,
  chime,
  readBlocked,
  readSound,
  subscribeBlocked,
  shouldRingAgain,
  subscribeSound,
  unlockSound,
} from "@/lib/chime";
import { money } from "@/lib/format";
import { publishPending } from "@/lib/pending-store";
import { arrivals, printOrderTicket } from "@/lib/kitchen-print";
import { autoAcceptedOrders } from "@/lib/ops-actions";
import { autoPrintSince, readAutoPrint } from "@/lib/ticket-printing";
import { coalesce, concernsOrders, pollDelay } from "@/lib/live";
import { useT } from "./i18n-provider";
import { useLiveUpdates } from "./use-live-updates";

/**
 * How soon after a live update the kitchen checks: changes that arrive
 * together are one check.
 */
const LIVE_CHECK_MS = 750;

/** While an order waits to be accepted, the chime repeats this often. */
const RING_AGAIN_MS = 15000;

/** Checks that fail in a row before the kitchen is warned (audit NF-120). */
const FAILURES_BEFORE_WARNING = 2;

/**
 * Tells the kitchen the moment an order arrives.
 *
 * It asks the API for orders still waiting to be accepted at the branch on
 * screen - at once when the live-update server says an order changed
 * (tracker G-20), and on a timer as well: every 8 s (30 s in a background
 * tab) without the live connection, every 30 s (60 s) with it. A new one rings a chime (see the header's sound
 * button), flashes the browser tab and shows a banner with a link to it; the
 * banner stays while anything is waiting, so an order cannot sit unseen just
 * because the chime was missed.
 *
 * With a POS connected (docs/integrations/pos-api.md), new orders go to the
 * POS and are shown here without ringing; only an order the POS did not
 * take - not received in time, or received and not accepted - rings, as if
 * there were no POS. When the POS cannot be reached, a red line says so and
 * every new order rings.
 *
 * The pages that list orders (the dashboard and Orders) are refreshed on the
 * same beat, so stage changes made by the driver or another device appear
 * without anyone pressing reload. Pages with forms (menu, hours) are left
 * alone; only the banner updates there.
 */
export function LiveOrderAlerts() {
  const t = useT();
  const router = useRouter();
  const pathname = usePathname();

  const [pending, setPending] = useState<PendingOrder[]>([]);
  const [fresh, setFresh] = useState<Set<string>>(new Set());
  const [failing, setFailing] = useState(false);
  const [pos, setPos] = useState<PosAttention | null>(null);
  const failures = useRef(0);
  const soundOn = useSyncExternalStore(subscribeSound, readSound, () => true);
  const soundBlocked = useSyncExternalStore(subscribeBlocked, readBlocked, () => false);

  const seen = useRef<Set<string> | null>(null);
  // Orders accepted automatically already seen (restaurant ops, item 3).
  const seenAuto = useRef<Set<string> | null>(null);
  const autoBranch = useRef<string | null>(null);
  const lastRing = useRef(0);
  const pathRef = useRef(pathname);

  // The check below, reachable from the live-update handler.
  const tickRef = useRef<(() => Promise<void>) | null>(null);
  const soon = useRef<ReturnType<typeof coalesce> | null>(null);
  const onLive = useCallback((type: string) => {
    if (concernsOrders(type)) soon.current?.trigger();
  }, []);
  const connected = useLiveUpdates(onLive);
  const connectedRef = useRef(connected);

  useEffect(() => {
    connectedRef.current = connected;
  }, [connected]);

  useEffect(() => {
    const pending = coalesce(() => void tickRef.current?.(), LIVE_CHECK_MS);
    soon.current = pending;
    return () => {
      pending.cancel();
      soon.current = null;
    };
  }, []);

  useEffect(() => {
    pathRef.current = pathname;
  }, [pathname]);

  // The first click or key press anywhere allows sound for the rest of the shift.
  useEffect(() => {
    checkSoundAllowed();
    const unlock = () => void unlockSound();
    window.addEventListener("pointerdown", unlock);
    window.addEventListener("keydown", unlock);
    return () => {
      window.removeEventListener("pointerdown", unlock);
      window.removeEventListener("keydown", unlock);
    };
  }, []);

  // Flash the tab title while new orders wait and the tab is not in front.
  useEffect(() => {
    if (pending.length === 0) return;
    const original = document.title.replace(/^\(\d+\) .*? · /, "");
    const alert = `(${pending.length}) ${t("live.tabTitle")} · ${original}`;
    let on = false;
    const timer = window.setInterval(() => {
      if (document.visibilityState === "visible") {
        document.title = original;
        return;
      }
      on = !on;
      document.title = on ? alert : original;
    }, 1000);
    return () => {
      window.clearInterval(timer);
      document.title = original;
    };
  }, [pending.length, t]);

  useEffect(() => {
    let cancelled = false;

    const tick = async () => {
      const [orders, attention] = await Promise.all([pendingOrders(), integrationAttention()]);
      if (cancelled) return;

      /*
       * A check that fails used to be ignored, so alerts stopped without a
       * word and orders sat unseen (audit NF-120). After two failures in a
       * row the kitchen is told, loudly, until checking works again.
       */
      if (orders === null) {
        failures.current += 1;
        if (failures.current === FAILURES_BEFORE_WARNING) {
          setFailing(true);
          if (readSound()) chime();
        }
        return;
      }

      failures.current = 0;
      setFailing(false);
      setPos(attention);

      // With a working POS, only the orders it did not take.
      const ringable = ordersToRing(orders, attention);

      // A new order rang already this round: an automatic one adds no second chime.
      let rang = false;

      if (seen.current === null) {
        // First look: whatever is already waiting is shown, but not rung.
        seen.current = new Set(ringable.map((o) => o.id));
      } else {
        const arrived = ringable.filter((o) => !seen.current!.has(o.id));
        if (arrived.length > 0) {
          arrived.forEach((o) => seen.current!.add(o.id));
          setFresh(new Set(arrived.map((o) => o.id)));
          if (readSound()) {
            chime();
            rang = true;
            lastRing.current = Date.now();
          }
        } else if (readSound() && shouldRingAgain(ringable.length, lastRing.current, Date.now(), RING_AGAIN_MS)) {
          // Still waiting: ring again until someone accepts it.
          chime();
          lastRing.current = Date.now();
        }
      }

      setPending(orders);
      publishPending(orders);

      /*
       * Accepted automatically: one chime each, never repeated (nobody has
       * to press Accept), and the ticket printed when automatic printing is
       * on for this branch on this screen.
       */
      const auto = await autoAcceptedOrders();
      if (!cancelled && auto !== null) {
        // Another branch chosen: a first look again, not a burst of chimes.
        if (autoBranch.current !== auto.branchId) {
          autoBranch.current = auto.branchId;
          seenAuto.current = null;
        }
        const { seen: next, fresh } = arrivals(seenAuto.current, auto.ids);
        seenAuto.current = next;
        if (fresh.length > 0) {
          if (readSound() && !rang) {
            chime();
            lastRing.current = Date.now();
          }
          if (autoPrintSince(readAutoPrint(), auto.branchId) !== null) {
            for (const id of fresh) void printOrderTicket(id);
          }
        }
      }

      const path = pathRef.current;
      if (document.visibilityState === "visible" && (path === "/" || path.startsWith("/orders"))) {
        router.refresh();
      }
    };

    tickRef.current = tick;

    let timer: number | undefined;
    const schedule = () => {
      timer = window.setTimeout(async () => {
        await tick();
        if (!cancelled) schedule();
      }, pollDelay(document.visibilityState === "visible", connectedRef.current));
    };

    // Coming back to the tab checks at once.
    const onVisible = () => {
      if (document.visibilityState === "visible") void tick();
    };

    void tick().then(schedule);
    document.addEventListener("visibilitychange", onVisible);
    return () => {
      cancelled = true;
      tickRef.current = null;
      window.clearTimeout(timer);
      document.removeEventListener("visibilitychange", onVisible);
    };
  }, [router]);

  /*
   * Keep the kitchen screen awake while the portal is open (audit OP-11): a
   * tablet that dims and sleeps stops showing - and ringing for - new
   * orders. Browsers without the Wake Lock API simply skip this.
   */
  useEffect(() => {
    let lock: WakeLockSentinel | null = null;
    const request = async () => {
      try {
        if ("wakeLock" in navigator && document.visibilityState === "visible") {
          lock = await navigator.wakeLock.request("screen");
        }
      } catch {
        // Battery saver or a browser policy said no; nothing to do.
      }
    };
    void request();
    document.addEventListener("visibilitychange", request);
    return () => {
      document.removeEventListener("visibilitychange", request);
      void lock?.release().catch(() => undefined);
    };
  }, []);

  if (failing) {
    return (
      <div role="alert" className="border-t border-red-300 bg-red-50">
        <p className="px-4 py-2.5 text-sm font-semibold text-red-900 sm:px-6">{t("live.checkFailing")}</p>
      </div>
    );
  }

  const soundBar =
    soundOn && soundBlocked ? (
      <button
        type="button"
        onClick={() => void unlockSound().then(chime)}
        className="block w-full border-t border-amber-300 bg-amber-100 px-4 py-2.5 text-center text-sm font-semibold text-amber-950 hover:bg-amber-200"
      >
        {t("live.tapForSound")}
      </button>
    ) : null;

  const posLine =
    pos?.connected && !pos.healthy ? (
      <div role="alert" className="border-t border-red-300 bg-red-50">
        <p className="mx-auto max-w-6xl px-4 py-2.5 text-sm font-semibold text-red-900">
          {t("live.posDown", { provider: pos.provider ?? "POS" })}
        </p>
      </div>
    ) : null;
  const needed = new Set((pos?.orders ?? []).map((o) => o.id));

  if (pending.length === 0) {
    return (
      <>
        {soundBar}
        {posLine}
      </>
    );
  }

  return (
    <>
    {soundBar}
    {posLine}
    <div className="border-t border-brand/40 bg-brand-soft">
      <div
        role="status"
        aria-live="polite"
        className="flex flex-wrap items-center gap-x-3 gap-y-2 px-4 py-2.5 sm:px-6"
      >
        <span className="relative flex h-2.5 w-2.5">
          <span className="absolute inline-flex h-full w-full animate-ping rounded-full bg-brand opacity-75 motion-reduce:animate-none" />
          <span className="relative inline-flex h-2.5 w-2.5 rounded-full bg-brand" />
        </span>
        <span className="text-sm font-semibold">{t("live.waiting", { count: pending.length })}</span>
        {pos?.connected && pos.healthy && needed.size > 0 && <span className="text-sm text-red-900">{t("live.posNotTaken")}</span>}
        <ul className="flex flex-wrap gap-2">
          {pending.slice(0, 4).map((order) => (
            <li key={order.id}>
              <Link
                href={`/orders/${order.id}`}
                className={`inline-flex min-h-9 items-center gap-2 rounded-lg bg-surface px-2.5 py-1 text-sm shadow-sm ring-1 ring-line hover:ring-black/30 ${
                  fresh.has(order.id) ? "ring-2 ring-brand" : ""
                }`}
              >
                <span className="font-semibold tabular-nums">{order.reference}</span>
                <span className="text-black/60">
                  {t("common.items", { count: order.item_count })} ·{" "}
                  {money(order.total_centimes, order.currency)}
                </span>
                {pos?.connected && pos.healthy && !needed.has(order.id) && (
                  <span className="text-xs text-black/60">{t("live.sentToPos")}</span>
                )}
                <span className="font-medium underline">{t("live.open")}</span>
              </Link>
            </li>
          ))}
        </ul>
      </div>
    </div>
    </>
  );
}
