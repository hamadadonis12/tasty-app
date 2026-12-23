"use server";

import { cookies } from "next/headers";
import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { money } from "./format";
import { isLocale } from "./i18n/messages";
import { LOCALE_COOKIE, getT } from "./i18n/server";
import type { DeliveryDetail, LiveSnapshot } from "./types";

/**
 * Everything the fleet portal changes, as server actions: the browser never
 * holds the token. Each returns a plain result for the form to show, with
 * the API's own sentence when it refuses.
 */
export type ActionResult = { ok: boolean; message: string | null; fields?: Record<string, string[]> };

async function run(call: () => Promise<unknown>, done: string | null, paths: string[]): Promise<ActionResult> {
  try {
    await call();
    for (const path of paths) revalidatePath(path);
    return { ok: true, message: done };
  } catch (error) {
    if (error instanceof ApiError) {
      const fields = error.fieldErrors;
      const first = Object.values(fields).flat()[0];
      return { ok: false, message: first ?? error.message, fields };
    }
    return { ok: false, message: (await getT())("common.unreachable") };
  }
}

/** The live map's next picture, every few seconds. Null when it could not be read. */
export async function refreshLive(): Promise<LiveSnapshot | null> {
  try {
    return await api<LiveSnapshot>("/fleet/live");
  } catch {
    return null;
  }
}

export async function deliveryDetail(id: string): Promise<DeliveryDetail | null> {
  try {
    return await api<DeliveryDetail>(`/fleet/deliveries/${encodeURIComponent(id)}`);
  } catch {
    return null;
  }
}

export async function releaseDelivery(id: string, reason: string, key: string): Promise<ActionResult> {
  const t = await getT();
  return run(
    () => api(`/fleet/deliveries/${encodeURIComponent(id)}/release`, { method: "POST", body: { reason }, idempotencyKey: key }),
    t("live.handBackDone"),
    ["/"],
  );
}

export async function messageDrivers(text: string, driverIds: string[], key: string): Promise<ActionResult> {
  const t = await getT();
  try {
    const result = await api<{ sent_to: number }>("/fleet/messages", {
      method: "POST",
      body: { text, driver_ids: driverIds.length > 0 ? driverIds : null },
      idempotencyKey: key,
    });
    return { ok: true, message: t("message.sent", { count: result.sent_to }) };
  } catch (error) {
    if (error instanceof ApiError) return { ok: false, message: Object.values(error.fieldErrors).flat()[0] ?? error.message };
    return { ok: false, message: t("common.unreachable") };
  }
}

export async function addDriver(phone: string, key: string): Promise<ActionResult> {
  const t = await getT();
  try {
    const result = await api<{ name: string | null }>("/fleet/drivers", { method: "POST", body: { phone }, idempotencyKey: key });
    revalidatePath("/drivers");
    return { ok: true, message: t("drivers.added", { name: result.name ?? phone }) };
  } catch (error) {
    if (error instanceof ApiError) return { ok: false, message: Object.values(error.fieldErrors).flat()[0] ?? error.message };
    return { ok: false, message: t("common.unreachable") };
  }
}

/**
 * Add a driver by name, phone and vehicle (portal redesign, Dec 2026). Someone
 * already signed up with that number joins at once; otherwise they join the
 * moment they sign up in the driver app with it.
 */
export async function inviteDriver(
  details: { name: string; phone: string; vehicle_type: string; plate: string },
  key: string,
): Promise<ActionResult & { joined?: boolean; driverId?: string }> {
  const t = await getT();
  try {
    const result = await api<{ joined: boolean; driver_id?: string; name?: string | null }>("/fleet/driver-invites", {
      method: "POST",
      body: { ...details, plate: details.plate === "" ? null : details.plate },
      idempotencyKey: key,
    });
    revalidatePath("/drivers");
    return result.joined
      ? { ok: true, joined: true, driverId: result.driver_id, message: t("drivers.added", { name: result.name ?? details.name }) }
      : { ok: true, joined: false, message: t("drivers.invited", { name: details.name, phone: details.phone }) };
  } catch (error) {
    if (error instanceof ApiError) return { ok: false, message: Object.values(error.fieldErrors).flat()[0] ?? error.message };
    return { ok: false, message: t("common.unreachable") };
  }
}

/** Take back a driver added who has not signed up yet. */
export async function cancelInvite(id: string): Promise<ActionResult> {
  const t = await getT();
  return run(() => api(`/fleet/driver-invites/${encodeURIComponent(id)}`, { method: "DELETE" }), t("drivers.removed"), ["/drivers"]);
}

/** Send one of the driver's papers; TastyLife checks it. */
export async function sendPaper(driverId: string, form: FormData): Promise<ActionResult> {
  const body = new FormData();
  for (const name of ["type", "file", "expires_on"]) {
    const value = form.get(name);
    if (value !== null && value !== "") body.set(name, value);
  }
  const t = await getT();
  return run(() => api(`/fleet/drivers/${encodeURIComponent(driverId)}/documents`, { method: "POST", body }), t("drivers.paperSent"), ["/drivers", `/drivers/${driverId}`]);
}

export async function pauseDriver(id: string, reason: string): Promise<ActionResult> {
  return run(() => api(`/fleet/drivers/${encodeURIComponent(id)}/pause`, { method: "POST", body: { reason } }), null, ["/drivers", "/"]);
}

export async function resumeDriver(id: string): Promise<ActionResult> {
  return run(() => api(`/fleet/drivers/${encodeURIComponent(id)}/resume`, { method: "POST" }), null, ["/drivers", "/"]);
}

export async function releaseDriver(id: string, reason: string): Promise<ActionResult> {
  return run(() => api(`/fleet/drivers/${encodeURIComponent(id)}/release`, { method: "POST", body: { reason } }), null, ["/drivers", "/"]);
}

export async function recordHandIn(id: string, amountMinor: number, currency: string, note: string, key: string): Promise<ActionResult> {
  const t = await getT();
  try {
    const result = await api<{ fleet_holds_minor: number; currency: string }>(`/fleet/drivers/${encodeURIComponent(id)}/cash-hand-ins`, {
      method: "POST",
      body: { amount_minor: amountMinor, currency, note: note === "" ? null : note },
      idempotencyKey: key,
    });
    revalidatePath("/drivers");
    revalidatePath("/money");
    return { ok: true, message: t("drivers.handInDone", { amount: money(result.fleet_holds_minor, result.currency) }) };
  } catch (error) {
    if (error instanceof ApiError) return { ok: false, message: Object.values(error.fieldErrors).flat()[0] ?? error.message };
    return { ok: false, message: t("common.unreachable") };
  }
}

export async function bookShift(driverId: string, startsAt: string, endsAt: string, key: string): Promise<ActionResult> {
  const t = await getT();
  return run(
    () => api("/fleet/shifts", { method: "POST", body: { driver_id: driverId, starts_at: startsAt, ends_at: endsAt }, idempotencyKey: key }),
    t("shifts.booked_ok"),
    ["/shifts"],
  );
}

export async function cancelShift(id: string): Promise<ActionResult> {
  return run(() => api(`/fleet/shifts/${encodeURIComponent(id)}`, { method: "DELETE" }), null, ["/shifts"]);
}

export async function saveTargets(targets: Record<string, number[]>): Promise<ActionResult> {
  return run(() => api("/fleet/shift-targets", { method: "PUT", body: { targets } }), null, ["/shifts"]);
}

export async function addMember(name: string, email: string, role: string): Promise<ActionResult> {
  const t = await getT();
  try {
    const result = await api<{ invitation_sent: boolean }>("/fleet/members", { method: "POST", body: { name, email, role } });
    revalidatePath("/team");
    return { ok: true, message: result.invitation_sent ? t("team.added", { email }) : t("team.addedNoMail") };
  } catch (error) {
    if (error instanceof ApiError) return { ok: false, message: Object.values(error.fieldErrors).flat()[0] ?? error.message };
    return { ok: false, message: t("common.unreachable") };
  }
}

export async function removeMember(id: number): Promise<ActionResult> {
  return run(() => api(`/fleet/members/${id}`, { method: "DELETE" }), null, ["/team"]);
}

export async function switchLanguage(locale: string): Promise<void> {
  if (!isLocale(locale)) return;
  (await cookies()).set(LOCALE_COOKIE, locale, { httpOnly: false, sameSite: "lax", path: "/", maxAge: 60 * 60 * 24 * 365 });
  revalidatePath("/", "layout");
}
