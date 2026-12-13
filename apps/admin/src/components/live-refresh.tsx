"use client";

import { usePathname, useRouter } from "next/navigation";
import { useCallback, useEffect, useRef, useState } from "react";

import { coalesce, concernsOperations, concernsSupport, refreshDelay } from "@/lib/live";
import { BUSINESS_TIME_ZONE, cityTime } from "@/lib/format";
import { useLocale, useT } from "./i18n-provider";
import { useLiveUpdates } from "./use-live-updates";

/** Pages that watch things move. Pages with forms are left alone. */
const LIVE_PAGES = new Set(["/", "/deliveries", "/drivers", "/live-map"]);

/** The support chat queue and each chat, which follow the support channel. */
const isChatPage = (path: string): boolean => path === "/support/chats" || path.startsWith("/support/chats/");

/**
 * How soon after a live update the page reloads: a busy minute of changes
 * is a reload every couple of seconds at most, not one per change.
 */
const LIVE_RELOAD_MS = 2_000;

/**
 * Keeps the operations views current without anyone pressing reload.
 *
 * The page's server data is fetched again (router.refresh keeps scroll
 * position and anything typed) as soon as the live-update server says an
 * order or a delivery moved (tracker G-20), and on a timer as well: every
 * 10 s without the live connection, every 60 s with it. Only while the tab is
 * in front, so a console left open in the background costs the API nothing.
 */
export function LiveRefresh() {
  const t = useT();
  const locale = useLocale();
  const router = useRouter();
  const pathname = usePathname();
  const chat = isChatPage(pathname);
  const live = LIVE_PAGES.has(pathname) || chat;
  const chatRef = useRef(chat);
  useEffect(() => {
    chatRef.current = chat;
  }, [chat]);
  const [updatedAt, setUpdatedAt] = useState<Date | null>(null);

  const reloadRef = useRef<(() => void) | null>(null);
  const soon = useRef<ReturnType<typeof coalesce> | null>(null);
  const onLive = useCallback((type: string) => {
    if (concernsOperations(type) || (chatRef.current && concernsSupport(type))) soon.current?.trigger();
  }, []);
  const connected = useLiveUpdates(onLive);
  const connectedRef = useRef(connected);

  useEffect(() => {
    connectedRef.current = connected;
  }, [connected]);

  useEffect(() => {
    const pending = coalesce(() => reloadRef.current?.(), LIVE_RELOAD_MS);
    soon.current = pending;
    return () => {
      pending.cancel();
      soon.current = null;
    };
  }, []);

  useEffect(() => {
    if (!live) return;

    const tick = () => {
      if (document.visibilityState !== "visible") return;
      router.refresh();
      setUpdatedAt(new Date());
    };
    reloadRef.current = tick;

    let timer: number | undefined;
    const schedule = () => {
      timer = window.setTimeout(() => {
        tick();
        schedule();
      }, refreshDelay(connectedRef.current));
    };
    schedule();

    const onVisible = () => {
      if (document.visibilityState === "visible") tick();
    };
    document.addEventListener("visibilitychange", onVisible);

    return () => {
      reloadRef.current = null;
      window.clearTimeout(timer);
      document.removeEventListener("visibilitychange", onVisible);
    };
  }, [live, router]);

  if (!live) return null;

  return (
    <span
      className="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-800"
      title={t(connected ? "live.hintConnected" : "live.hint")}
    >
      <span className="relative flex h-2 w-2">
        <span className="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-500 opacity-60 motion-reduce:animate-none" />
        <span className="relative inline-flex h-2 w-2 rounded-full bg-emerald-500" />
      </span>
      {updatedAt
        ? t("live.updated", {
            // Kinshasa time, named, like every other time in the console
            // (staging report, finding 10): it used to be the viewer's clock.
            time: cityTime(updatedAt, locale, BUSINESS_TIME_ZONE, true),
          })
        : t("live.label")}
    </span>
  );
}
