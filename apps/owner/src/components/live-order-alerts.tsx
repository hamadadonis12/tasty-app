"use client";

import Link from "next/link";
import { usePathname, useRouter } from "next/navigation";
import { useEffect, useRef, useState, useSyncExternalStore } from "react";

import { pendingOrders, type PendingOrder } from "@/lib/actions";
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
import { useT } from "./i18n-provider";

/** How often the kitchen asks for new orders while the page is in front. */
const POLL_MS = 8000;

/**
 * And while it is in the background (audit OP-11). Every 8 s from every open
 * tab all shift was tens of thousands of requests; a hidden tab still rings,
 * just a little later.
 */
const HIDDEN_POLL_MS = 30000;

/** While an order waits to be accepted, the chime repeats this often. */
const RING_AGAIN_MS = 15000;

/** Checks that fail in a row before the kitchen is warned (audit NF-120). */
const FAILURES_BEFORE_WARNING = 2;

/**
 * Tells the kitchen the moment an order arrives.
 *
 * Every few seconds it asks the API for orders still waiting to be accepted at
 * the branch on screen. A new one rings a chime (see the header's sound
 * button), flashes the browser tab and shows a banner with a link to it; the
 * banner stays while anything is waiting, so an order cannot sit unseen just
 * because the chime was missed.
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
  const failures = useRef(0);
  const soundOn = useSyncExternalStore(subscribeSound, readSound, () => true);
  const soundBlocked = useSyncExternalStore(subscribeBlocked, readBlocked, () => false);

  const seen = useRef<Set<string> | null>(null);
  const lastRing = useRef(0);
  const pathRef = useRef(pathname);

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
      const orders = await pendingOrders();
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

      if (seen.current === null) {
        // First look: whatever is already waiting is shown, but not rung.
        seen.current = new Set(orders.map((o) => o.id));
      } else {
        const arrived = orders.filter((o) => !seen.current!.has(o.id));
        if (arrived.length > 0) {
          arrived.forEach((o) => seen.current!.add(o.id));
          setFresh(new Set(arrived.map((o) => o.id)));
          if (readSound()) {
            chime();
            lastRing.current = Date.now();
          }
        } else if (readSound() && shouldRingAgain(orders.length, lastRing.current, Date.now(), RING_AGAIN_MS)) {
          // Still waiting: ring again until someone accepts it.
          chime();
          lastRing.current = Date.now();
        }
      }

      setPending(orders);

      const path = pathRef.current;
      if (document.visibilityState === "visible" && (path === "/" || path.startsWith("/orders"))) {
        router.refresh();
      }
    };

    let timer: number | undefined;
    const schedule = () => {
      timer = window.setTimeout(async () => {
        await tick();
        if (!cancelled) schedule();
      }, document.visibilityState === "visible" ? POLL_MS : HIDDEN_POLL_MS);
    };

    // Coming back to the tab checks at once.
    const onVisible = () => {
      if (document.visibilityState === "visible") void tick();
    };

    void tick().then(schedule);
    document.addEventListener("visibilitychange", onVisible);
    return () => {
      cancelled = true;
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
        <p className="mx-auto max-w-6xl px-4 py-2.5 text-sm font-semibold text-red-900">{t("live.checkFailing")}</p>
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

  if (pending.length === 0) return soundBar;

  return (
    <>
    {soundBar}
    <div className="border-t border-brand/30 bg-brand/10">
      <div
        role="status"
        aria-live="polite"
        className="mx-auto flex max-w-6xl flex-wrap items-center gap-x-3 gap-y-2 px-4 py-2.5"
      >
        <span className="relative flex h-2.5 w-2.5">
          <span className="absolute inline-flex h-full w-full animate-ping rounded-full bg-brand opacity-75 motion-reduce:animate-none" />
          <span className="relative inline-flex h-2.5 w-2.5 rounded-full bg-brand" />
        </span>
        <span className="text-sm font-semibold">{t("live.waiting", { count: pending.length })}</span>
        <ul className="flex flex-wrap gap-2">
          {pending.slice(0, 4).map((order) => (
            <li key={order.id}>
              <Link
                href={`/orders/${order.id}`}
                className={`inline-flex items-center gap-2 rounded-lg bg-white px-2.5 py-1 text-sm shadow-sm ring-1 ring-black/10 hover:ring-black/30 ${
                  fresh.has(order.id) ? "ring-2 ring-brand" : ""
                }`}
              >
                <span className="font-semibold tabular-nums">{order.reference}</span>
                <span className="text-black/60">
                  {t("common.items", { count: order.item_count })} ·{" "}
                  {money(order.total_centimes, order.currency)}
                </span>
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
