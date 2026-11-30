"use client";

import { usePathname, useRouter } from "next/navigation";
import { useEffect, useRef, useState } from "react";

import { useT } from "./i18n-provider";

const REFRESH_MS = 10_000;

/** Pages that watch things move. Pages with forms are left alone. */
const LIVE_PAGES = new Set(["/", "/deliveries", "/drivers"]);

/**
 * Keeps the operations views current without anyone pressing reload.
 *
 * Every few seconds the page's server data is fetched again (router.refresh
 * keeps scroll position and anything typed). Only while the tab is in front,
 * so a console left open in the background costs the API nothing.
 */
export function LiveRefresh() {
  const t = useT();
  const router = useRouter();
  const pathname = usePathname();
  const live = LIVE_PAGES.has(pathname);
  const [updatedAt, setUpdatedAt] = useState<Date | null>(null);
  const timer = useRef<number | null>(null);

  useEffect(() => {
    if (!live) return;

    const tick = () => {
      if (document.visibilityState !== "visible") return;
      router.refresh();
      setUpdatedAt(new Date());
    };

    timer.current = window.setInterval(tick, REFRESH_MS);
    const onVisible = () => {
      if (document.visibilityState === "visible") tick();
    };
    document.addEventListener("visibilitychange", onVisible);

    return () => {
      if (timer.current !== null) window.clearInterval(timer.current);
      document.removeEventListener("visibilitychange", onVisible);
    };
  }, [live, router]);

  if (!live) return null;

  return (
    <span
      className="inline-flex items-center gap-1.5 rounded-full bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-800"
      title={t("live.hint")}
    >
      <span className="relative flex h-2 w-2">
        <span className="absolute inline-flex h-full w-full animate-ping rounded-full bg-emerald-500 opacity-60 motion-reduce:animate-none" />
        <span className="relative inline-flex h-2 w-2 rounded-full bg-emerald-500" />
      </span>
      {updatedAt
        ? t("live.updated", {
            time: updatedAt.toLocaleTimeString([], { hour: "2-digit", minute: "2-digit", second: "2-digit" }),
          })
        : t("live.label")}
    </span>
  );
}
