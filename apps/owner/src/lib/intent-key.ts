"use client";

import { useRef } from "react";

/**
 * One duplicate-protection key per user action (audit NF-123).
 *
 * The key used to be made on the server for every call, so a double click or
 * a retry after a dropped connection sent two different keys and the API ran
 * the action twice. Here the browser keeps the same key until the action
 * succeeds (or the person changes what they are asking for), so repeats are
 * recognised as the same request.
 */
export function useIntentKey(): { key: (what?: string) => string; done: () => void } {
  const current = useRef<{ key: string; what: string } | null>(null);

  return {
    // A different request (another stage, another duration) gets a new key;
    // the same one asked again reuses it.
    key: (what = "") => {
      if (current.current === null || current.current.what !== what) {
        current.current = { key: crypto.randomUUID(), what };
      }
      return current.current.key;
    },
    done: () => {
      current.current = null;
    },
  };
}
