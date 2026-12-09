"use server";

import { createHash, randomUUID } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";

/**
 * Partner apps, API keys and webhooks (tracker G-126).
 *
 * Same contract as the console's other actions: server actions, so the
 * administrator's token stays on the server, and each returns a sentence
 * rather than throwing. A new key or signing secret comes back in that
 * sentence once - the API never shows it again.
 */
export type PartnerResult = { ok: boolean; message: string };

const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();

/**
 * The duplicate-protection key for one administrator action (review of PR #60).
 *
 * The form sends an id for the action (`form_id`, from DecisionForm): a
 * double click or a resent form repeats it, so the API acts once and the
 * console says the secret was shown the first time. The next action - a
 * second rotation, a second resend, made on purpose - has a new id, so it is
 * a new request. (The key used to come from a two-minute window: such a
 * second action was answered from the first, did nothing, and the console
 * said it was done.) Without an id, every call is a new request.
 */
function keyFor(form: FormData, path: string, body: unknown): string {
  const sent = text(form, "form_id");
  const action = /^[A-Za-z0-9-]{8,64}$/.test(sent) ? sent : randomUUID();
  return createHash("sha256").update(`${path}|${JSON.stringify(body)}|${action}`).digest("hex").slice(0, 64);
}

async function failure(error: unknown): Promise<PartnerResult> {
  const t = await getT();

  if (error instanceof ApiError) {
    const fields = Object.values(error.fieldErrors).flat();
    return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
  }

  return { ok: false, message: t("ops.failed") };
}

/**
 * The answer that carries a new key or secret. A repeated click is answered
 * from the first request, which never keeps the secret: then it says so.
 */
async function shownOnce(value: string | undefined, kind: "key" | "secret"): Promise<PartnerResult> {
  const t = await getT();

  if (value === undefined || value === "") return { ok: true, message: t("partners.alreadyShown") };

  return {
    ok: true,
    message: kind === "key" ? t("partners.keyShownOnce", { key: value }) : t("partners.secretShownOnce", { secret: value }),
  };
}

/** Create a partner app, or change one (name, scopes, restaurants, on/off). */
export async function savePartnerApp(_state: PartnerResult | null, form: FormData): Promise<PartnerResult> {
  const t = await getT();
  const id = text(form, "id");
  const body = {
    name: text(form, "name"),
    description: text(form, "description") || null,
    scopes: form.getAll("scopes").map(String),
    platform_wide: form.get("platform_wide") === "on",
    restaurant_ids: form.getAll("restaurant_ids").map(String).filter((value) => value !== ""),
    active: id === "" ? true : form.get("active") === "on",
  };

  if (body.name === "") return { ok: false, message: t("pricing.needName") };
  if (body.scopes.length === 0) return { ok: false, message: t("partners.needScope") };

  try {
    await api(id === "" ? "/admin/partners" : `/admin/partners/${id}`, {
      method: id === "" ? "POST" : "PATCH",
      body,
      ...(id === "" ? { idempotencyKey: keyFor(form, "partners", body) } : {}),
    });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/partners");
  return { ok: true, message: t("partners.saved") };
}

/** A new API key; the answer shows it once. */
export async function issuePartnerKey(_state: PartnerResult | null, form: FormData): Promise<PartnerResult> {
  const app = text(form, "app");

  try {
    const body = { name: text(form, "name") || "Key", expires_at: text(form, "expires_at") || null };
    const key = await api<{ key?: string }>(`/admin/partners/${app}/keys`, {
      method: "POST",
      body,
      // A double click makes one key (review of PR #48).
      idempotencyKey: keyFor(form, `partners/${app}/keys`, body),
    });
    revalidatePath("/partners");
    return shownOnce(key.key, "key");
  } catch (error) {
    return await failure(error);
  }
}

/** Replace a key (now, or after a grace period), or stop it. */
export async function changePartnerKey(_state: PartnerResult | null, form: FormData): Promise<PartnerResult> {
  const t = await getT();
  const app = text(form, "app");
  const key = text(form, "key");
  const action = text(form, "action");

  try {
    if (action === "rotate") {
      const grace = Number(text(form, "grace_hours") || "0");
      const body = { grace_hours: Number.isFinite(grace) ? Math.max(0, Math.min(168, Math.round(grace))) : 0 };
      const rotated = await api<{ key?: string }>(`/admin/partners/${app}/keys/${key}/rotate`, {
        method: "POST",
        body,
        idempotencyKey: keyFor(form, `partners/${app}/keys/${key}/rotate`, body),
      });
      revalidatePath("/partners");
      return shownOnce(rotated.key, "key");
    }

    await api(`/admin/partners/${app}/keys/${key}/revoke`, { method: "POST", idempotencyKey: keyFor(form, `partners/${app}/keys/${key}/revoke`, null) });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/partners");
  return { ok: true, message: t("partners.keyRevoked") };
}

/** A new webhook endpoint; the answer shows its signing secret once. */
export async function addPartnerWebhook(_state: PartnerResult | null, form: FormData): Promise<PartnerResult> {
  const t = await getT();
  const app = text(form, "app");
  const types = form.getAll("event_types").map(String);

  if (types.length === 0) return { ok: false, message: t("partners.needEvent") };

  try {
    const body = { url: text(form, "url"), event_types: types };
    const added = await api<{ secret?: string }>(`/admin/partners/${app}/webhooks`, {
      method: "POST",
      body,
      idempotencyKey: keyFor(form, `partners/${app}/webhooks`, body),
    });
    revalidatePath("/partners");
    return shownOnce(added.secret, "secret");
  } catch (error) {
    return await failure(error);
  }
}

/** Switch an endpoint on or off, change its events, rotate its secret or remove it. */
export async function changePartnerWebhook(_state: PartnerResult | null, form: FormData): Promise<PartnerResult> {
  const t = await getT();
  const base = `/admin/partners/${text(form, "app")}/webhooks/${text(form, "endpoint")}`;
  const action = text(form, "action");

  try {
    if (action === "rotate") {
      const rotated = await api<{ secret?: string }>(`${base}/rotate-secret`, { method: "POST", idempotencyKey: keyFor(form, `${base}/rotate-secret`, null) });
      revalidatePath("/partners");
      return shownOnce(rotated.secret, "secret");
    }

    if (action === "remove") {
      await api(base, { method: "DELETE" });
    } else {
      const types = form.getAll("event_types").map(String);
      await api(base, {
        method: "PATCH",
        body: { active: form.get("active") === "on", ...(types.length > 0 ? { event_types: types } : {}) },
      });
    }
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/partners");
  return { ok: true, message: t("partners.saved") };
}

/** Send a logged event again, now. */
export async function redeliverWebhook(_state: PartnerResult | null, form: FormData): Promise<PartnerResult> {
  const t = await getT();

  try {
    const path = `/admin/partner-webhook-deliveries/${text(form, "delivery")}/redeliver`;
    await api(path, { method: "POST", idempotencyKey: keyFor(form, path, null) });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath(`/partners/${text(form, "app")}/webhooks/${text(form, "endpoint")}`);
  return { ok: true, message: t("partners.redelivered") };
}
