"use server";

import { createHash, randomUUID } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import type { OpsResult } from "./decision-actions";
import { getT } from "./i18n/server";
import type { SandboxCredentials } from "./integration-types";

/**
 * POS integrations in the console (docs/integrations/pos-api.md). Same
 * contract as the other console actions: server actions, the
 * administrator's token stays on the server, each answers a sentence.
 */
const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();

/** One duplicate-protection key per button press (see partner-actions.ts). */
function keyFor(form: FormData, path: string): string {
  const sent = text(form, "form_id");
  const action = /^[A-Za-z0-9-]{8,64}$/.test(sent) ? sent : randomUUID();
  return createHash("sha256").update(`${path}|${action}`).digest("hex").slice(0, 64);
}

async function failure(error: unknown): Promise<OpsResult> {
  const t = await getT();

  if (error instanceof ApiError) {
    const fields = Object.values(error.fieldErrors).flat();
    return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
  }

  return { ok: false, message: t("ops.failed") };
}

async function done(message: string, connection?: string): Promise<OpsResult> {
  revalidatePath("/integrations");
  if (connection) revalidatePath(`/integrations/${connection}`);
  return { ok: true, message };
}

/** Connect a branch to a POS provider, in production or the sandbox. */
export async function createConnection(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const t = await getT();
  const body = { provider_id: text(form, "provider_id"), branch_id: text(form, "branch_id"), environment: text(form, "environment") || "production" };

  if (body.provider_id === "" || body.branch_id === "") return { ok: false, message: t("integrations.needProviderAndBranch") };

  try {
    await api("/admin/integrations/connections", { method: "POST", body, idempotencyKey: keyFor(form, "integrations/connections") });
  } catch (error) {
    return await failure(error);
  }

  return done(t("integrations.created"));
}

/** Switch on, switch off, remove, test, simulate an order, or send a delivery again. */
export async function changeConnection(_state: OpsResult | null, form: FormData): Promise<OpsResult> {
  const t = await getT();
  const id = text(form, "connection");
  const action = text(form, "action");
  const path = `/admin/integrations/connections/${id}`;

  try {
    switch (action) {
      case "enable":
        await api(`${path}/enable`, { method: "POST", body: {} });
        return done(t("integrations.switchedOn"), id);
      case "disable":
        await api(`${path}/disable`, { method: "POST", body: { reason: text(form, "reason") || null } });
        return done(t("integrations.switchedOff"), id);
      case "remove":
        await api(path, { method: "DELETE" });
        return done(t("integrations.removed"));
      case "test":
        await api(`${path}/test`, { method: "POST", body: {}, idempotencyKey: keyFor(form, `${path}/test`) });
        return done(t("integrations.testSent"), id);
      case "simulate":
        await api(`${path}/simulate-order`, {
          method: "POST",
          body: { fulfilment: text(form, "fulfilment") || "delivery" },
          idempotencyKey: keyFor(form, `${path}/simulate`),
        });
        return done(t("integrations.simulated"), id);
      case "resend":
        await api(`${path}/deliveries/${text(form, "delivery")}/resend`, { method: "POST", body: {}, idempotencyKey: keyFor(form, `${path}/resend/${text(form, "delivery")}`) });
        return done(t("integrations.resent"), id);
      case "webhook": {
        const answer = await api<{ secret?: string | null }>(`${path}/webhook`, {
          method: "PUT",
          body: { url: text(form, "url"), event_types: form.getAll("event_types").map(String) },
          idempotencyKey: keyFor(form, `${path}/webhook`),
        });
        return done(answer.secret ? t("integrations.secretShownOnce", { secret: answer.secret }) : t("integrations.saved"), id);
      }
      case "revoke_key":
        await api(`${path}/keys/${text(form, "key")}/revoke`, { method: "POST", body: {} });
        return done(t("int.keyRevoked"), id);
      case "rotate_secret": {
        const answer = await api<{ secret: string }>(`${path}/rotate-secret`, { method: "POST", body: {}, idempotencyKey: keyFor(form, `${path}/rotate-secret`) });
        return done(t("integrations.secretShownOnce", { secret: answer.secret }), id);
      }
      default:
        return { ok: false, message: t("ops.failed") };
    }
  } catch (error) {
    return await failure(error);
  }
}

export type SandboxResult = { ok: boolean; message: string | null; credentials?: SandboxCredentials };

/**
 * Sandbox credentials for a POS company, shown once: a test location on the
 * demo restaurant (or a chosen branch), an API key, a signing secret and a
 * filled Postman environment.
 */
export async function issueSandboxCredentials(providerId: string, branchId: string, webhookUrl: string, key: string = randomUUID()): Promise<SandboxResult> {
  try {
    const credentials = await api<SandboxCredentials>("/admin/integrations/sandbox-credentials", {
      method: "POST",
      body: { provider_id: providerId, branch_id: branchId || null, webhook_url: webhookUrl || null },
      idempotencyKey: key,
    });
    revalidatePath("/integrations");
    return { ok: true, message: null, credentials };
  } catch (error) {
    const result = await failure(error);
    return { ok: false, message: result.message };
  }
}
