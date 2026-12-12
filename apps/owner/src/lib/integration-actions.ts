"use server";

import { randomUUID } from "node:crypto";
import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import { ownedRestaurants, selectedBranch } from "./session";
import type { PosAttention } from "./integration-types";

/**
 * The Integrations page's actions (docs/integrations/pos-api.md). A new API
 * key or signing secret comes back once, in `shown`: the API keeps only a
 * hash of the key and never answers the secret again.
 */
export type IntegrationResult = { ok: boolean; message: string | null; shown?: string | null };

async function failure(error: unknown): Promise<IntegrationResult> {
  if (error instanceof ApiError) {
    const fields = Object.values(error.fieldErrors).flat();
    return { ok: false, message: fields[0] ?? error.message };
  }

  return { ok: false, message: (await getT())("common.genericFailure") };
}

const base = (branchId: string) => `/owner/branches/${branchId}/integration`;

async function run(call: () => Promise<unknown>, shown?: (answer: unknown) => string | null): Promise<IntegrationResult> {
  try {
    const answer = await call();
    revalidatePath("/integrations");
    return { ok: true, message: null, shown: shown ? shown(answer) : null };
  } catch (error) {
    return await failure(error);
  }
}

export async function enableIntegration(branchId: string, autoAccept: boolean): Promise<IntegrationResult> {
  return run(() => api(`${base(branchId)}/enable`, { method: "POST", body: { auto_accept: autoAccept } }));
}

export async function disableIntegration(branchId: string): Promise<IntegrationResult> {
  return run(() => api(`${base(branchId)}/disable`, { method: "POST", body: {} }));
}

export async function setAutoAccept(branchId: string, autoAccept: boolean): Promise<IntegrationResult> {
  return run(() => api(base(branchId), { method: "PATCH", body: { auto_accept: autoAccept } }));
}

export async function issueIntegrationKey(branchId: string, name: string, key: string = randomUUID()): Promise<IntegrationResult> {
  return run(
    () => api<{ key?: string }>(`${base(branchId)}/keys`, { method: "POST", body: { name: name || "POS" }, idempotencyKey: key }),
    (answer) => (answer as { key?: string }).key ?? null,
  );
}

export async function rotateIntegrationKey(branchId: string, keyId: string, graceHours: number, key: string = randomUUID()): Promise<IntegrationResult> {
  return run(
    () => api<{ key?: string }>(`${base(branchId)}/keys/${keyId}/rotate`, { method: "POST", body: { grace_hours: graceHours }, idempotencyKey: key }),
    (answer) => (answer as { key?: string }).key ?? null,
  );
}

export async function revokeIntegrationKey(branchId: string, keyId: string): Promise<IntegrationResult> {
  return run(() => api(`${base(branchId)}/keys/${keyId}/revoke`, { method: "POST", body: {} }));
}

export async function saveIntegrationWebhook(branchId: string, url: string, eventTypes: string[], key: string = randomUUID()): Promise<IntegrationResult> {
  return run(
    () => api<{ secret?: string | null }>(`${base(branchId)}/webhook`, { method: "PUT", body: { url, event_types: eventTypes }, idempotencyKey: key }),
    (answer) => (answer as { secret?: string | null }).secret ?? null,
  );
}

export async function rotateIntegrationSecret(branchId: string, key: string = randomUUID()): Promise<IntegrationResult> {
  return run(
    () => api<{ secret?: string }>(`${base(branchId)}/webhook/rotate-secret`, { method: "POST", body: {}, idempotencyKey: key }),
    (answer) => (answer as { secret?: string }).secret ?? null,
  );
}

export async function testIntegration(branchId: string, key: string = randomUUID()): Promise<IntegrationResult> {
  return run(() => api(`${base(branchId)}/test`, { method: "POST", body: {}, idempotencyKey: key }));
}

export async function resendIntegrationDelivery(branchId: string, deliveryId: string, key: string = randomUUID()): Promise<IntegrationResult> {
  return run(() => api(`${base(branchId)}/deliveries/${deliveryId}/resend`, { method: "POST", body: {}, idempotencyKey: key }));
}

/**
 * For the kitchen screen: is a POS connected and working, and which new
 * orders it did not take. Null when it cannot be read (the screen then rings
 * for every order, as without a POS: better twice than never).
 */
export async function integrationAttention(): Promise<PosAttention | null> {
  try {
    const branch = await selectedBranch(await ownedRestaurants());
    if (branch.id === "" || branch.isAll) return null;
    return await api<PosAttention>(`${base(branch.id)}/attention`);
  } catch {
    return null;
  }
}
