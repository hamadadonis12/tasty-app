/**
 * Live updates from TastyLife's live-update server (tracker G-20).
 *
 * The API pushes "something changed" over a WebSocket (Laravel Reverb, which
 * speaks the Pusher protocol). This file holds the decisions, kept apart from
 * React and the browser so they can be tested: where the socket is, which
 * channels this portal listens to, how a channel is authorised, and how
 * often the portal still checks on its own.
 *
 * The socket is only ever a hint to look again sooner. The pages keep
 * checking on a timer, more slowly while the socket works, so a dropped
 * connection costs a few seconds, never a missed order.
 */

/** What the browser needs to open the socket. Never the session token. */
export type LiveConfig = {
  /** The live-update server's public key (not a secret). */
  key: string;
  /** Full address, e.g. wss://api.example.com/app/<key>. */
  url: string;
  /** The private channels to join, as the API named them. */
  channels: string[];
};

/** The part of the API's GET /events answer used here. */
export type EventFeed = {
  channels?: string[] | null;
  socket?: { key?: string | null; path?: string | null; url?: string | null } | null;
};

/**
 * Channels this portal joins. The restaurant portal listens to its
 * restaurants and branches: a staff member who is also a customer or a
 * driver does not need those here. Anything else is refused by the
 * authorisation route too.
 */
const CHANNEL = /^private-(restaurant|branch)\.\d{1,18}$/;

export function channelAllowed(name: string): boolean {
  return CHANNEL.test(name);
}

/** The id the live-update server gave this connection, e.g. "1234.5678". */
export function socketIdValid(id: string): boolean {
  return /^\d{1,20}\.\d{1,20}$/.test(id);
}

/**
 * Where to connect, or null to rely on checking alone.
 *
 * The portal reaches the API over the private network, so the API's own
 * address is no use to a browser. TASTYLIFE_SOCKET_URL is the public address
 * (wss://api.example.com) and wins; otherwise the API's configured public
 * socket address; otherwise nothing, and the portal keeps checking as before.
 */
export function liveConfig(feed: EventFeed | null | undefined, socketBase: string | undefined): LiveConfig | null {
  const key = feed?.socket?.key ?? "";
  if (!/^[A-Za-z0-9_-]{1,100}$/.test(key)) return null;

  const channels = (feed?.channels ?? []).filter(channelAllowed);
  if (channels.length === 0) return null;

  const base = (socketBase ?? "").trim().replace(/\/+$/, "");
  const url = base !== "" ? `${base}/app/${key}` : (feed?.socket?.url ?? "");

  if (!/^wss?:\/\//.test(url)) return null;

  try {
    new URL(url);
  } catch {
    return null;
  }

  return { key, url, channels: [...new Set(channels)] };
}

/** The pusher-js settings for a socket address. */
export type SocketOptions = {
  cluster: string;
  wsHost: string;
  wsPort: number;
  wssPort: number;
  wsPath: string;
  forceTLS: boolean;
  enabledTransports: ("ws" | "wss")[];
  disableStats: boolean;
  channelAuthorization: { endpoint: string; transport: "ajax" };
};

/** Where the browser asks to join a private channel: this portal, never the API. */
export const AUTH_ENDPOINT = "/live/auth";

export function socketOptions(config: LiveConfig): SocketOptions {
  const url = new URL(config.url);
  const tls = url.protocol === "wss:";
  const port = url.port === "" ? (tls ? 443 : 80) : Number(url.port);
  // pusher-js adds "/app/<key>" itself; anything before it is a prefix.
  const prefix = url.pathname.replace(new RegExp(`/app/${config.key}/?$`), "").replace(/\/+$/, "");

  return {
    // Required by pusher-js's types; unused once wsHost is given.
    cluster: "",
    wsHost: url.hostname,
    wsPort: port,
    wssPort: port,
    wsPath: prefix,
    forceTLS: tls,
    enabledTransports: tls ? ["wss"] : ["ws"],
    disableStats: true,
    channelAuthorization: { endpoint: AUTH_ENDPOINT, transport: "ajax" },
  };
}

/** Events that mean the kitchen's orders or availability may have changed. */
export function concernsOrders(type: string): boolean {
  return (
    type === "order.changed" ||
    type === "delivery.assigned" ||
    type === "delivery.stage_changed" ||
    type === "restaurant.availability_changed"
  );
}

/**
 * How long to wait before checking for waiting orders again.
 *
 * Without the socket: every 8 s in front, every 30 s in the background (as
 * before, audit OP-11). With it: every 30 s and 60 s - the socket says when
 * something arrived, and the slow check is the safety net.
 */
export function pollDelay(visible: boolean, connected: boolean): number {
  if (connected) return visible ? 30_000 : 60_000;
  return visible ? 8_000 : 30_000;
}

/**
 * Remembers which events were already handled.
 *
 * One change reaches a restaurant owner twice - on the restaurant's channel
 * and on the branch's - with the same event id. Bounded, so a long shift
 * cannot grow it.
 */
export function eventDeduper(limit = 200): (eventId: unknown) => boolean {
  const seen = new Set<string>();
  return (eventId) => {
    if (typeof eventId !== "string" || eventId === "") return true;
    if (seen.has(eventId)) return false;
    seen.add(eventId);
    if (seen.size > limit) seen.delete(seen.values().next().value as string);
    return true;
  };
}

/**
 * Runs `work` soon after the first call, once, however many calls arrive in
 * between: ten orders changing in one second are one refresh, not ten.
 */
export function coalesce(work: () => void, waitMs: number, timers: Pick<typeof globalThis, "setTimeout" | "clearTimeout"> = globalThis): {
  trigger: () => void;
  cancel: () => void;
} {
  let timer: ReturnType<typeof setTimeout> | null = null;
  return {
    trigger: () => {
      if (timer !== null) return;
      timer = timers.setTimeout(() => {
        timer = null;
        work();
      }, waitMs);
    },
    cancel: () => {
      if (timer !== null) timers.clearTimeout(timer);
      timer = null;
    },
  };
}
