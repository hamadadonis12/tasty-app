"use client";

import { useEffect, useRef, useState } from "react";

import { eventDeduper, socketOptions } from "@/lib/live";
import { liveSocket } from "@/lib/live-actions";

/**
 * Listens to the live-update server while the page is open (tracker G-20).
 *
 * Calls `onEvent` with the event's type each time the API says something
 * changed, and returns whether the socket is connected right now, so the
 * caller can check less often while it is. pusher-js reconnects by itself
 * after a drop. Without a socket address, or when anything fails, nothing
 * happens and the caller's own timer carries on as before.
 */
export function useLiveUpdates(onEvent: (type: string) => void): boolean {
  const [connected, setConnected] = useState(false);
  const handler = useRef(onEvent);

  useEffect(() => {
    handler.current = onEvent;
  }, [onEvent]);

  useEffect(() => {
    let stopped = false;
    let disconnect: (() => void) | null = null;

    void (async () => {
      const config = await liveSocket().catch(() => null);
      if (stopped || config === null) return;

      // Loaded only when there is a socket to open.
      const { default: Pusher } = await import("pusher-js");
      if (stopped) return;

      const pusher = new Pusher(config.key, socketOptions(config));
      const fresh = eventDeduper();

      pusher.connection.bind("state_change", (states: { current: string }) => {
        setConnected(states.current === "connected");
      });

      for (const name of config.channels) {
        pusher.subscribe(name).bind_global((type: string, data: unknown) => {
          // The protocol's own messages (subscription succeeded, errors).
          if (type.startsWith("pusher:") || type.startsWith("pusher_internal:")) return;
          const eventId = typeof data === "object" && data !== null ? (data as { event_id?: unknown }).event_id : undefined;
          if (fresh(eventId)) handler.current(type);
        });
      }

      disconnect = () => pusher.disconnect();
    })();

    return () => {
      stopped = true;
      disconnect?.();
      setConnected(false);
    };
  }, []);

  return connected;
}
