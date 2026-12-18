"use server";

import { createHash, randomUUID } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { APPS, COMPONENT_STATES, INCIDENT_IMPACTS, INCIDENT_STATUSES, PLATFORMS } from "./app-settings-types";
import { getT } from "./i18n/server";
import { fromKinshasaInput } from "./kinshasa-time";

/**
 * Actions of the "App settings" and "Status page" pages (enterprise gaps
 * A8). Server actions, so the token stays on the server; each answers a
 * sentence to show beside the button.
 */
export type SettingsResult = { ok: boolean; message: string };

const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();
const on = (form: FormData, name: string): boolean => form.get(name) === "on" || form.get(name) === "true";

async function failure(error: unknown): Promise<SettingsResult> {
  const t = await getT();
  if (error instanceof ApiError) {
    const fields = Object.values(error.fieldErrors).flat();
    return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
  }
  return { ok: false, message: t("ops.failed") };
}

function keyFor(form: FormData, path: string, body: unknown): string {
  const sent = text(form, "form_id");
  const action = /^[A-Za-z0-9-]{8,64}$/.test(sent) ? sent : randomUUID();
  return createHash("sha256").update(`${path}|${JSON.stringify(body)}|${action}`).digest("hex").slice(0, 64);
}

/** Save the whole "App settings" form. */
export async function saveAppSettings(_state: SettingsResult | null, form: FormData): Promise<SettingsResult> {
  const t = await getT();

  const versions: Record<string, Record<string, unknown>> = {};
  for (const app of APPS) {
    versions[app] = {};
    for (const platform of PLATFORMS) {
      const p = `${app}.${platform}`;
      versions[app][platform] = {
        minimum: text(form, `${p}.minimum`),
        latest: text(form, `${p}.latest`),
        force: on(form, `${p}.force`),
        store_url: text(form, `${p}.store_url`) || null,
      };
    }
  }

  const until = text(form, "maintenance.until");
  const body = {
    versions,
    flags: form.getAll("flags").map(String),
    maintenance: {
      customer: on(form, "maintenance.customer"),
      driver: on(form, "maintenance.driver"),
      message_en: text(form, "maintenance.message_en"),
      message_fr: text(form, "maintenance.message_fr"),
      // A time typed in the form is Kinshasa time (UTC+1).
      until: until ? fromKinshasaInput(until) : null,
    },
    support: {
      phone: text(form, "support.phone") || null,
      email: text(form, "support.email") || null,
      whatsapp: text(form, "support.whatsapp") || null,
    },
  };

  try {
    await api("/admin/app-settings", { method: "PUT", body });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/app-settings");
  return { ok: true, message: t("appSettings.saved") };
}

/** Set a component's state by hand, or clear it to follow the alerts. */
export async function overrideComponent(_state: SettingsResult | null, form: FormData): Promise<SettingsResult> {
  const t = await getT();
  const key = text(form, "component");
  const state = text(form, "state");
  if (!/^[a-z_]{2,32}$/.test(key) || (state !== "" && !(COMPONENT_STATES as string[]).includes(state))) {
    return { ok: false, message: t("ops.failed") };
  }

  try {
    await api(`/admin/status-page/components/${key}`, { method: "PUT", body: { state: state || null, note: text(form, "note") || null } });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/status-page");
  return { ok: true, message: t("statusPage.componentSaved") };
}

/** Open an incident note, in English and French. */
export async function openIncident(_state: SettingsResult | null, form: FormData): Promise<SettingsResult> {
  const t = await getT();
  const body = {
    title_en: text(form, "title_en"),
    title_fr: text(form, "title_fr"),
    impact: text(form, "impact"),
    status: text(form, "status"),
    components: form.getAll("components").map(String),
    body_en: text(form, "body_en"),
    body_fr: text(form, "body_fr"),
  };
  if (!(INCIDENT_IMPACTS as string[]).includes(body.impact) || !(INCIDENT_STATUSES as string[]).includes(body.status)) {
    return { ok: false, message: t("ops.failed") };
  }
  if (body.components.length === 0) return { ok: false, message: t("statusPage.chooseComponent") };
  if (!body.title_en || !body.title_fr || !body.body_en || !body.body_fr) return { ok: false, message: t("statusPage.bothLanguages") };

  try {
    await api("/admin/status-page/incidents", { method: "POST", body, idempotencyKey: keyFor(form, "status-page/incidents", body) });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/status-page");
  return { ok: true, message: t("statusPage.incidentOpened") };
}

/** Add a dated message to an incident (and move it on, e.g. to resolved). */
export async function addIncidentUpdate(_state: SettingsResult | null, form: FormData): Promise<SettingsResult> {
  const t = await getT();
  const id = text(form, "incident");
  const body = { status: text(form, "status"), body_en: text(form, "body_en"), body_fr: text(form, "body_fr") };
  if (!/^[0-9a-f-]{36}$/i.test(id) || !(INCIDENT_STATUSES as string[]).includes(body.status)) return { ok: false, message: t("ops.failed") };
  if (!body.body_en || !body.body_fr) return { ok: false, message: t("statusPage.bothLanguages") };

  const path = `/admin/status-page/incidents/${id}/updates`;
  try {
    await api(path, { method: "POST", body, idempotencyKey: keyFor(form, path, body) });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/status-page");
  return { ok: true, message: t("statusPage.updateAdded") };
}

/** The order and on/off of the customer app's Home rows (Marketing page). */
export async function saveHomeRows(_state: SettingsResult | null, form: FormData): Promise<SettingsResult> {
  const t = await getT();
  let rows: { key: string; on: boolean }[];
  try {
    const parsed: unknown = JSON.parse(text(form, "home_rows"));
    if (!Array.isArray(parsed)) throw new Error("not a list");
    rows = parsed.map((row: { key?: unknown; on?: unknown }) => ({ key: String(row.key), on: row.on === true }));
  } catch {
    return { ok: false, message: t("ops.failed") };
  }

  try {
    await api("/admin/app-settings", { method: "PUT", body: { home_rows: rows } });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/marketing");
  revalidatePath("/app-settings");
  return { ok: true, message: t("homeRows.saved") };
}
