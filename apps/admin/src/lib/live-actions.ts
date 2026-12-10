"use server";

import { api } from "./api";
import { liveConfig, type EventFeed, type LiveConfig } from "./live";

/**
 * Where this browser may listen for live updates, or null (tracker G-20).
 *
 * Asked of the API with the session token on this server; the browser gets
 * the socket's address, its public key and the channel names, never the
 * token. Null whenever anything is missing or fails: the console then keeps
 * reloading on its timer, as it always has.
 */
export async function liveSocket(): Promise<LiveConfig | null> {
  try {
    const feed = await api<EventFeed>("/events?limit=1");
    return liveConfig(feed, process.env.TASTYLIFE_SOCKET_URL);
  } catch {
    return null;
  }
}
