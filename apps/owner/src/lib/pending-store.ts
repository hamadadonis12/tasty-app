import type { PendingOrder } from "./actions";

/*
 * The orders waiting to be accepted, as the live alerts last saw them, for
 * the top bar's bell. The alerts component does the checking (and the
 * ringing); this only passes its latest list along, so the bell never asks
 * the API on its own.
 */
let current: PendingOrder[] = [];
const listeners = new Set<() => void>();
const EMPTY: PendingOrder[] = [];

export function publishPending(orders: PendingOrder[]): void {
  current = orders;
  listeners.forEach((listener) => listener());
}

export function readPending(): PendingOrder[] {
  return current;
}

export function readPendingOnServer(): PendingOrder[] {
  return EMPTY;
}

export function subscribePending(listener: () => void): () => void {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}
