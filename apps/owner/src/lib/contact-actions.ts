"use server";

/**
 * The restaurant's messages and calls with an order's driver and customer
 * (RestaurantChat and DeliveryCalls in the API). The page polls these; the
 * branch's live channel only says when to look sooner.
 */

import { randomUUID } from "node:crypto";

import { ApiError, api } from "./api";

export type ChatThread = "driver" | "customer";

export type ChatMessage = {
  id: number;
  from: "restaurant" | "driver" | "customer";
  mine: boolean;
  text: string;
  quick_reply: string | null;
  masked: boolean;
  client_id: string | null;
  sent_at: string;
  read_at: string | null;
};

export type ChatView = {
  thread: ChatThread;
  open: boolean;
  closed_because: string | null;
  can_write: boolean;
  other: { role: string; first_name: string };
  unread: number;
  quick_replies: { code: string; text: string }[];
  messages: ChatMessage[];
  privacy_note: string;
  unread_by_thread: { driver: number; customer: number };
};

export type CallView = {
  id: string;
  status: "ringing" | "active" | "ended" | "declined" | "missed" | "cancelled" | "failed";
  direction: "outgoing" | "incoming";
  me: string;
  other: { role: string; first_name: string };
  order_id: string | null;
  order_reference: string;
  ringing_until: string;
  answered_at: string | null;
  ended_at: string | null;
  end_reason: string | null;
  duration_seconds: number | null;
  /** Where to connect through (STUN, and TURN with a password that expires). */
  connection?: { ice_servers: { urls: string | string[]; username?: string; credential?: string }[]; relay?: boolean };
};

type Result<T> = { ok: true; data: T } | { ok: false; message: string; reason?: string };

async function attempt<T>(run: () => Promise<T>): Promise<Result<T>> {
  try {
    return { ok: true, data: await run() };
  } catch (error) {
    if (error instanceof ApiError) {
      return { ok: false, message: error.message, reason: typeof error.details.reason === "string" ? error.details.reason : undefined };
    }
    return { ok: false, message: "Could not reach TastyLife. Try again in a moment." };
  }
}

const UUID = /^[0-9a-f-]{36}$/i;

export async function readChat(order: string, thread: ChatThread, after = 0): Promise<Result<ChatView>> {
  if (!UUID.test(order)) return { ok: false, message: "Not found" };
  return attempt(() => api<ChatView>(`/owner/orders/${order}/chat/${thread}${after > 0 ? `?after=${after}` : ""}`));
}

export async function sendChat(order: string, thread: ChatThread, text: string | null, quickReply: string | null, clientId?: string): Promise<Result<ChatMessage>> {
  if (!UUID.test(order)) return { ok: false, message: "Not found" };
  return attempt(() =>
    api<ChatMessage>(`/owner/orders/${order}/chat/${thread}`, {
      method: "POST",
      body: { text: quickReply ? null : text, quick_reply: quickReply, client_id: clientId ?? randomUUID() },
    }),
  );
}

export async function markChatRead(order: string, thread: ChatThread, upTo: number): Promise<void> {
  if (!UUID.test(order) || upTo < 1) return;
  await attempt(() => api(`/owner/orders/${order}/chat/${thread}/read`, { method: "POST", body: { up_to: upTo } }));
}

export async function startCall(order: string, who: ChatThread): Promise<Result<CallView>> {
  if (!UUID.test(order)) return { ok: false, message: "Not found" };
  return attempt(() => api<CallView>(`/owner/orders/${order}/calls/${who}`, { method: "POST" }));
}

export async function currentCall(): Promise<CallView | null> {
  const result = await attempt(() => api<CallView | null>("/calls/current"));
  return result.ok ? result.data : null;
}

export async function callAction(call: string, action: "accept" | "decline" | "end", reason?: string): Promise<Result<CallView>> {
  if (!UUID.test(call)) return { ok: false, message: "Not found" };
  return attempt(() => api<CallView>(`/calls/${call}/${action}`, { method: "POST", body: reason ? { reason } : {} }));
}

export async function sendSignals(call: string, signals: { kind: "offer" | "answer" | "candidate"; payload: string }[]): Promise<boolean> {
  if (!UUID.test(call) || signals.length === 0) return false;
  const result = await attempt(() => api(`/calls/${call}/signals`, { method: "POST", body: { signals } }));
  return result.ok;
}

export async function readSignals(call: string, after: number): Promise<Result<{ call: CallView; signals: { id: number; kind: string; payload: string }[]; last_id: number }>> {
  if (!UUID.test(call)) return { ok: false, message: "Not found" };
  return attempt(() => api(`/calls/${call}/signals?after=${after}`));
}
