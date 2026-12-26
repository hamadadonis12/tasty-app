"use server";

import { cookies } from "next/headers";
import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { money } from "./format";
import { isLocale } from "./i18n/messages";
import { LOCALE_COOKIE, getT } from "./i18n/server";
import type { Alert, DeliveryDetail, DriverDetail, LiveSnapshot, SearchResult, ShiftRequest, Sidebar, SupportChat } from "./types";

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
  details: { name: string; phone: string; vehicle_type: string; plate: string; language?: string; send_sms?: boolean },
  key: string,
): Promise<ActionResult & { joined?: boolean; driverId?: string; inviteId?: string; sms?: string }> {
  const t = await getT();
  try {
    const result = await api<{ joined: boolean; driver_id?: string; name?: string | null; sms?: string; invite?: { id: string } }>("/fleet/driver-invites", {
      method: "POST",
      body: { ...details, plate: details.plate === "" ? null : details.plate },
      idempotencyKey: key,
    });
    revalidatePath("/drivers");
    return result.joined
      ? { ok: true, joined: true, driverId: result.driver_id, message: t("drivers.added", { name: result.name ?? details.name }) }
      : { ok: true, joined: false, inviteId: result.invite?.id, sms: result.sms, message: t("drivers.invited", { name: details.name, phone: details.phone }) };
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

/* --- Portal redesign (Dec 2026) ------------------------------------------- */

/** The side bar's counts; null when TastyLife could not be reached (the top bar then says so). */
export async function refreshSidebar(): Promise<Sidebar | null> {
  try {
    return await api<Sidebar>("/fleet/sidebar");
  } catch {
    return null;
  }
}

/** What needs someone now, for the bell. */
export async function currentAlerts(): Promise<Alert[] | null> {
  try {
    return (await api<LiveSnapshot>("/fleet/live")).alerts;
  } catch {
    return null;
  }
}

export async function searchFleet(q: string): Promise<SearchResult> {
  if (q.trim().length < 2) return { drivers: [], deliveries: [] };
  try {
    return await api<SearchResult>(`/fleet/search?q=${encodeURIComponent(q.trim())}`);
  } catch {
    return { drivers: [], deliveries: [] };
  }
}

export async function supportChat(): Promise<SupportChat | undefined> {
  try {
    return await api<SupportChat>("/fleet/support");
  } catch {
    return undefined;
  }
}

export async function writeSupport(body: string): Promise<ActionResult & { chat?: SupportChat }> {
  const t = await getT();
  try {
    const chat = await api<SupportChat>("/fleet/support/messages", { method: "POST", body: { body } });
    return { ok: true, message: null, chat };
  } catch (error) {
    if (error instanceof ApiError) return { ok: false, message: Object.values(error.fieldErrors).flat()[0] ?? error.message };
    return { ok: false, message: t("common.unreachable") };
  }
}

export async function copyLastWeek(start: string, key: string): Promise<ActionResult> {
  const t = await getT();
  try {
    const result = await api<{ copied: number; skipped: number }>("/fleet/shifts/copy-week", { method: "POST", body: { start }, idempotencyKey: key });
    revalidatePath("/shifts");
    return { ok: true, message: t("shifts.copied", { copied: result.copied, skipped: result.skipped }) };
  } catch (error) {
    if (error instanceof ApiError) return { ok: false, message: Object.values(error.fieldErrors).flat()[0] ?? error.message };
    return { ok: false, message: t("common.unreachable") };
  }
}

export async function decideRequest(id: string, approve: boolean, note: string, giveTo: string | null): Promise<ActionResult & { request?: ShiftRequest }> {
  const t = await getT();
  try {
    const request = await api<ShiftRequest>(`/fleet/shift-requests/${encodeURIComponent(id)}/decide`, {
      method: "POST",
      body: { approve, note: note === "" ? null : note, give_to: giveTo },
    });
    revalidatePath("/shifts");
    return { ok: true, message: approve ? t("requests.approvedDone") : t("requests.declinedDone"), request };
  } catch (error) {
    if (error instanceof ApiError) return { ok: false, message: Object.values(error.fieldErrors).flat()[0] ?? error.message };
    return { ok: false, message: t("common.unreachable") };
  }
}

export async function addNote(driverId: string, body: string): Promise<ActionResult & { notes?: DriverDetail["notes"] }> {
  const t = await getT();
  try {
    const notes = await api<DriverDetail["notes"]>(`/fleet/drivers/${encodeURIComponent(driverId)}/notes`, { method: "POST", body: { body } });
    revalidatePath(`/drivers/${driverId}`);
    return { ok: true, message: t("notes.saved"), notes };
  } catch (error) {
    if (error instanceof ApiError) return { ok: false, message: Object.values(error.fieldErrors).flat()[0] ?? error.message };
    return { ok: false, message: t("common.unreachable") };
  }
}

export async function disagreeStatement(week: string, text: string): Promise<ActionResult> {
  const t = await getT();
  return run(() => api(`/fleet/statements/${encodeURIComponent(week)}/disagree`, { method: "POST", body: { text } }), t("statement.disagreeSent"), []);
}

/** Text the app link to a driver who was saved without sending. */
export async function sendInvite(id: string): Promise<ActionResult> {
  const t = await getT();
  try {
    const result = await api<{ sms: string }>(`/fleet/driver-invites/${encodeURIComponent(id)}/send`, { method: "POST" });
    revalidatePath("/drivers");
    return result.sms === "sent" ? { ok: true, message: t("drivers.smsSent") } : { ok: false, message: t(result.sms === "not_configured" ? "drivers.smsNotConfigured" : "drivers.smsFailed") };
  } catch (error) {
    if (error instanceof ApiError) return { ok: false, message: Object.values(error.fieldErrors).flat()[0] ?? error.message };
    return { ok: false, message: t("common.unreachable") };
  }
}

export async function changeRole(id: number, role: string): Promise<ActionResult> {
  const t = await getT();
  return run(() => api(`/fleet/members/${id}`, { method: "PATCH", body: { role } }), t("team.roleChanged"), ["/team"]);
}
