"use server";

import { createHash, randomUUID } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";

/**
 * The Team page's actions (tracker B1): invite an administrator, set their
 * roles and cities, stop or restart them, and make, edit or delete a role.
 *
 * Server actions like the rest of the console, so the token stays on the
 * server; each returns a sentence. The API decides every rule (nobody gives
 * what they do not hold, the last Super admin stays) and its refusal is what
 * the person reads.
 */
export type TeamResult = { ok: boolean; message: string };

const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();
const many = (form: FormData, name: string): string[] =>
  [...new Set(form.getAll(name).map((value) => String(value).trim()).filter((value) => value !== ""))];

/** One key per action: a double click acts once (see partner-actions.ts). */
function keyFor(form: FormData, path: string, body: unknown): string {
  const sent = text(form, "form_id");
  const action = /^[A-Za-z0-9-]{8,64}$/.test(sent) ? sent : randomUUID();
  return createHash("sha256").update(`${path}|${JSON.stringify(body)}|${action}`).digest("hex").slice(0, 64);
}

async function failure(error: unknown): Promise<TeamResult> {
  const t = await getT();

  if (error instanceof ApiError) {
    // Field messages for a form mistake; otherwise the API's own sentence
    // (a refusal can carry a list of permission names, which is not one).
    const fields = error.code === "VALIDATION_FAILED" ? Object.values(error.fieldErrors).flat() : [];
    return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
  }

  return { ok: false, message: t("ops.failed") };
}

/** Invite someone by email, with their roles and cities. */
export async function inviteAdministrator(_state: TeamResult | null, form: FormData): Promise<TeamResult> {
  const t = await getT();
  const body = { name: text(form, "name"), email: text(form, "email"), roles: many(form, "roles"), cities: many(form, "cities") };

  if (body.name === "" || body.email === "") return { ok: false, message: t("action.ownerFields") };
  if (body.roles.length === 0) return { ok: false, message: t("team.chooseRole") };

  try {
    const result = await api<{ invitation_sent: boolean }>("/admin/administrators", {
      method: "POST",
      body,
      idempotencyKey: keyFor(form, "administrators", body),
    });
    revalidatePath("/team");
    return {
      ok: true,
      message: result.invitation_sent ? t("action.ownerInvited", { name: body.name }) : t("action.ownerNotEmailed", { name: body.name }),
    };
  } catch (error) {
    return await failure(error);
  }
}

/** Set an administrator's roles and cities at once. No city ticked: every city. */
export async function updateAccess(_state: TeamResult | null, form: FormData): Promise<TeamResult> {
  const t = await getT();
  const user = text(form, "user");
  const body = { roles: many(form, "roles"), cities: many(form, "cities") };

  try {
    await api(`/admin/team/members/${encodeURIComponent(user)}/access`, { method: "PUT", body });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/team");
  return { ok: true, message: t("team.accessSaved") };
}

/** Stop an administrator (they are signed out everywhere) or let them back in. */
export async function setActive(_state: TeamResult | null, form: FormData): Promise<TeamResult> {
  const t = await getT();
  const user = encodeURIComponent(text(form, "user"));
  const stop = text(form, "action") === "deactivate";
  const reason = text(form, "reason");

  if (reason.length < 3) return { ok: false, message: t("team.needReason") };

  try {
    await api(`/admin/accounts/${user}/${stop ? "suspend" : "reinstate"}`, { method: "POST", body: { reason } });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/team");
  return { ok: true, message: t(stop ? "team.deactivated" : "team.reactivated") };
}

/** Make a role, or change one of the team's own. */
export async function saveRole(_state: TeamResult | null, form: FormData): Promise<TeamResult> {
  const t = await getT();
  const id = text(form, "role");
  const body = { name: text(form, "name"), description: text(form, "description") || null, permissions: many(form, "permissions") };

  if (body.name.length < 2) return { ok: false, message: t("team.needRoleName") };
  if (body.permissions.length === 0) return { ok: false, message: t("team.needPermission") };

  try {
    if (id === "") {
      await api("/admin/team/roles", { method: "POST", body, idempotencyKey: keyFor(form, "team/roles", body) });
    } else {
      await api(`/admin/team/roles/${encodeURIComponent(id)}`, { method: "PATCH", body });
    }
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/team");
  return { ok: true, message: t(id === "" ? "team.roleCreated" : "team.roleSaved", { name: body.name }) };
}

/** Delete one of the team's own roles, once nobody holds it. */
export async function deleteRole(_state: TeamResult | null, form: FormData): Promise<TeamResult> {
  const t = await getT();

  try {
    await api(`/admin/team/roles/${encodeURIComponent(text(form, "role"))}`, { method: "DELETE" });
  } catch (error) {
    return await failure(error);
  }

  revalidatePath("/team");
  return { ok: true, message: t("team.roleDeleted") };
}
