"use client";

import { useRouter } from "next/navigation";
import { useEffect } from "react";

/** Minutes without a click, key or scroll before the console signs out. */
const IDLE_MINUTES = 20;

/**
 * Sign out an unattended console (audit NF-143).
 *
 * The live pages refresh themselves, so an unattended laptop used to stay
 * fully usable for the session's whole four hours. After 20 minutes with no
 * one touching it, the session is ended on the server and the browser goes
 * to the sign-in page.
 */
export function IdleSignOut() {
  const router = useRouter();

  useEffect(() => {
    let timer: number;
    const reset = () => {
      window.clearTimeout(timer);
      timer = window.setTimeout(() => {
        // A POST from this page: a GET to /signout ends a session only
        // with the server's proof (security review L3).
        void fetch("/signout?reason=expired", { method: "POST", credentials: "same-origin" })
          .catch(() => undefined)
          .finally(() => router.push("/login?session=expired"));
      }, IDLE_MINUTES * 60_000);
    };

    const events = ["pointerdown", "keydown", "scroll", "touchstart"] as const;
    events.forEach((name) => window.addEventListener(name, reset, { passive: true }));
    reset();

    return () => {
      window.clearTimeout(timer);
      events.forEach((name) => window.removeEventListener(name, reset));
    };
  }, [router]);

  return null;
}
