/**
 * Live updates from TastyLife's live-update server (tracker G-20).
 *
 * The API pushes "something changed" over a WebSocket (Laravel Reverb, which
 * speaks the Pusher protocol). This file holds the decisions, kept apart from
 * React and the browser so they can be tested: where the socket is, which
 * channels the console listens to, how a channel is authorised, and how
 * often the console still reloads on its own.
 *
 * The socket is only ever a hint to look again sooner. The pages keep
 * reloading on a timer, more slowly while the socket works, so a dropped
 * connection costs a few seconds, never a stale page for long.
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
 * Channels the console joins: the operations channel, which says that an
 * order or a delivery moved and nothing more (EventBus::publish in the API),
 * and the support channel, which says which chat changed (close-out: live
 * support chat). Anything else is refused by the authorisation route too.
 */
const CHANNEL = /^private-(operations|support)$/;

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
 * The console reaches the API over the private network, so the API's own
 * address is no use to a browser. TASTYLIFE_SOCKET_URL is the public address
 * (wss://api.example.com) and wins; otherwise the API's configured public
 * socket address; otherwise nothing, and the console reloads as before.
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

/** Where the browser asks to join a private channel: this console, never the API. */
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

/** Events that mean the operations pages may have changed. */
export function concernsOperations(type: string): boolean {
  return (
    type === "order.changed" ||
    type === "delivery.assigned" ||
    type === "delivery.stage_changed" ||
    type === "restaurant.availability_changed"
  );
}

/** A support chat changed: the chat queue and the open chat read again. */
export function concernsSupport(type: string): boolean {
  return type === "support_chat.changed";
}

/**
 * How long to wait before reloading an operations page on the timer.
 *
 * Every 10 s without the socket, as before. With it, every 60 s: the socket
 * says when something moved, and the slow reload is the safety net.
 */
export function refreshDelay(connected: boolean): number {
  return connected ? 60_000 : 10_000;
}

/**
 * Remembers which events were already handled.
 *
 * A reconnecting socket can hear one change twice, with the same event id.
 * Bounded, so a long day cannot grow it.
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
 * between: ten orders changing in one second are one reload, not ten.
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
