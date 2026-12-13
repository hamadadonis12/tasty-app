"use server";

import { createHash } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import { fromKinshasaInput, unchangedFromInput } from "./kinshasa-time";

/**
 * Everything this console can change.
 *
 * Each one is a server action, so the token never leaves the server and the
 * browser posts a form rather than a request it could forge the contents of.
 * All of them return a message instead of throwing: these are decisions an
 * administrator makes about real restaurants and real drivers, and the one
 * thing they must never do is fail silently and leave the page looking as
 * though the change went through.
 */
export type ActionResult = { ok: boolean; message: string };

/**
 * A duplicate-protection key for one request (audit AP-07).
 *
 * Made from what is being asked and a two-minute window: a double click, or
 * a form posted twice by a flaky connection, sends the same key and the API
 * answers the second with the first's result instead of acting twice. A
 * different request - another decision, another reason - gets another key.
 */
function keyFor(path: string, body: unknown = null): string {
  const window = Math.floor(Date.now() / 120_000);
  return createHash("sha256").update(`${path}|${JSON.stringify(body)}|${window}`).digest("hex").slice(0, 64);
}

async function failure(error: unknown, fallback: string): Promise<ActionResult> {
  if (error instanceof ApiError) {
    const t = await getT();
    const fields = Object.values(error.fieldErrors).flat();
    const hint = typeof error.details.hint === "string" ? error.details.hint : null;
    const reference = typeof error.details._request_id === "string" ? error.details._request_id : null;

    // The API's own hint and the request id are passed on (audit NF-147).
    const parts = [
      fields.length > 0 ? fields.join(" ") : error.message,
      hint,
      reference ? t("errors.reference", { id: reference }) : null,
    ];

    return { ok: false, message: parts.filter((part) => part !== null && part !== "").join(" ") };
  }

  return { ok: false, message: fallback };
}

/**
 * Decide a driver's KYC.
 *
 * This is somebody's ability to earn, so a refusal carries a reason and the
 * backend records who decided it. The console does not keep its own copy of
 * the decision: the page re-reads the driver afterwards.
 */
export async function decideKyc(
  _state: ActionResult | null,
  formData: FormData,
): Promise<ActionResult> {
  const t = await getT();
  const driver = String(formData.get("driver") ?? "");
  const decision = String(formData.get("decision") ?? "");
  const reason = String(formData.get("reason") ?? "").trim();

  if (driver === "" || decision === "") {
    return { ok: false, message: t("action.chooseDecision") };
  }

  if (decision !== "approved" && reason === "") {
    // The backend requires one; asking here saves a round trip and says why.
    return { ok: false, message: t("action.kycReason") };
  }

  try {
    const body = { decision, reason: reason === "" ? null : reason };
    await api(`/admin/drivers/${driver}/kyc`, {
      method: "POST",
      body,
      idempotencyKey: keyFor(`kyc/${driver}`, body),
    });
  } catch (error) {
    return await failure(error, t("action.kycFailed"));
  }

  revalidatePath("/drivers");
  revalidatePath(`/drivers/${driver}`);

  return { ok: true, message: t("action.kycDone") };
}

/** Activate, suspend or return a restaurant to pending. */
export async function changeRestaurantStatus(
  _state: ActionResult | null,
  formData: FormData,
): Promise<ActionResult> {
  const t = await getT();
  const restaurant = String(formData.get("restaurant") ?? "");
  const status = String(formData.get("status") ?? "");
  const reason = String(formData.get("reason") ?? "").trim();

  if (restaurant === "" || status === "") {
    return { ok: false, message: t("action.chooseStatus") };
  }

  if (status !== "active" && reason === "") {
    return {
      ok: false,
      message: t("action.statusReason"),
    };
  }

  try {
    const body = { status, reason: reason === "" ? null : reason };
    await api(`/admin/restaurants/${restaurant}/status`, {
      method: "POST",
      body,
      idempotencyKey: keyFor(`status/${restaurant}`, body),
    });
  } catch (error) {
    return await failure(error, t("action.statusFailed"));
  }

  revalidatePath("/restaurants");
  revalidatePath(`/restaurants/${restaurant}`);

  return { ok: true, message: t("action.statusDone") };
}

/** Invite an owner onto a restaurant. */
export async function createOwner(
  _state: ActionResult | null,
  formData: FormData,
): Promise<ActionResult> {
  const t = await getT();
  const name = String(formData.get("name") ?? "").trim();
  const email = String(formData.get("email") ?? "").trim();
  const restaurantId = String(formData.get("restaurant_id") ?? "");

  if (name === "" || email === "" || restaurantId === "") {
    return { ok: false, message: t("action.ownerFields") };
  }

  let invited: boolean;
  let delivers = true;

  try {
    const body = { name, email, restaurant_id: restaurantId };
    const result = await api<{ invitation_sent: boolean; mail_delivers?: boolean }>("/admin/owners", {
      method: "POST",
      body,
      idempotencyKey: keyFor("owners", body),
    });

    invited = result.invitation_sent;
    delivers = result.mail_delivers ?? true;
  } catch (error) {
    return await failure(error, t("action.ownerFailed"));
  }

  revalidatePath(`/restaurants/${restaurantId}`);

  // The account exists either way. Whether they can get into it today depends
  // on the email, so say which happened rather than claiming success.
  // Created either way (audit AP-09): a failed email is not "not created",
  // which made the retry fail with "email already taken".
  // A server with no mail service writes the email to its log only
  // (staging report, finding 1): say so instead of "emailed".
  if (invited && !delivers) return { ok: true, message: t("action.ownerNoMailService", { name }) };

  return invited
    ? { ok: true, message: t("action.ownerInvited", { name }) }
    : { ok: true, message: t("action.ownerNotEmailed", { name }) };
}

/**
 * Cancel a delivery that is already on the road.
 *
 * The most destructive thing here, which is why the reason is mandatory on
 * both sides and why the form asks for confirmation. The driver and the
 * customer both find out from the backend, not from this page.
 */
export async function cancelDelivery(
  _state: ActionResult | null,
  formData: FormData,
): Promise<ActionResult> {
  const t = await getT();
  const delivery = String(formData.get("delivery") ?? "");
  const reason = String(formData.get("reason") ?? "").trim();

  if (reason.length < 3) {
    return { ok: false, message: t("action.reasonLength") };
  }

  try {
    await api(`/admin/deliveries/${delivery}/cancel`, {
      method: "POST",
      body: { reason },
      idempotencyKey: keyFor(`cancel/${delivery}`, { reason }),
    });
  } catch (error) {
    return await failure(error, t("action.cancelFailed"));
  }

  revalidatePath("/deliveries");
  revalidatePath(`/deliveries/${delivery}`);

  return { ok: true, message: t("action.cancelDone") };
}

/** Take a delivery off its driver and put it back to dispatch. */
export async function reassignDelivery(
  _state: ActionResult | null,
  formData: FormData,
): Promise<ActionResult> {
  const t = await getT();
  const delivery = String(formData.get("delivery") ?? "");
  const reason = String(formData.get("reason") ?? "").trim();

  if (reason.length < 3) {
    return { ok: false, message: t("action.reasonLength") };
  }

  try {
    await api(`/admin/deliveries/${delivery}/reassign`, {
      method: "POST",
      body: { reason },
      idempotencyKey: keyFor(`reassign/${delivery}`, { reason }),
    });
  } catch (error) {
    return await failure(error, t("action.reassignFailed"));
  }

  revalidatePath("/deliveries");
  revalidatePath(`/deliveries/${delivery}`);

  return { ok: true, message: t("action.reassignDone") };
}

/**
 * Lift a handover-code lock after too many wrong codes (audit NF-137).
 *
 * The API had this since G-149, but the console had no button for it, so a
 * locked delivery could only be cancelled.
 */
export async function unlockHandover(
  _state: ActionResult | null,
  formData: FormData,
): Promise<ActionResult> {
  const t = await getT();
  const delivery = String(formData.get("delivery") ?? "");
  const reason = String(formData.get("reason") ?? "").trim();

  if (reason.length < 3) {
    return { ok: false, message: t("action.reasonLength") };
  }

  try {
    await api(`/admin/deliveries/${delivery}/handover/unlock`, {
      method: "POST",
      body: { reason },
      idempotencyKey: keyFor(`unlock/${delivery}`, { reason }),
    });
  } catch (error) {
    return await failure(error, t("action.unlockFailed"));
  }

  revalidatePath(`/deliveries/${delivery}`);

  return { ok: true, message: t("action.unlockDone") };
}

/**
 * Mark a delivery delivered (staging report R5): the food arrived but the
 * handover could not be confirmed in the app. The reason is required and
 * goes to the audit trail.
 */
export async function markDelivered(
  _state: ActionResult | null,
  formData: FormData,
): Promise<ActionResult> {
  const t = await getT();
  const delivery = String(formData.get("delivery") ?? "");
  const reason = String(formData.get("reason") ?? "").trim();

  if (reason.length < 3) {
    return { ok: false, message: t("action.reasonLength") };
  }

  try {
    await api(`/admin/deliveries/${delivery}/mark-delivered`, {
      method: "POST",
      body: { reason },
      idempotencyKey: keyFor(`mark-delivered/${delivery}`, { reason }),
    });
  } catch (error) {
    return await failure(error, t("action.markDeliveredFailed"));
  }

  revalidatePath(`/deliveries/${delivery}`);
  revalidatePath("/deliveries");

  return { ok: true, message: t("action.markDeliveredDone") };
}

/** Pause, resume or stop a promotion. */
export async function changePromotionState(
  _state: ActionResult | null,
  formData: FormData,
): Promise<ActionResult> {
  const t = await getT();
  const promotion = String(formData.get("promotion") ?? "");
  const state = String(formData.get("state") ?? "");
  const reason = String(formData.get("reason") ?? "").trim();

  try {
    const body = { state, reason: reason === "" ? null : reason };
    await api(`/admin/promotions/${promotion}/state`, {
      method: "POST",
      body,
      idempotencyKey: keyFor(`promotion/${promotion}`, body),
    });
  } catch (error) {
    return await failure(error, t("action.promotionFailed"));
  }

  revalidatePath("/promotions");

  return { ok: true, message: t("action.promotionDone") };
}

/** Place a restaurant in a promoted slot. */
export async function createPromotion(
  _state: ActionResult | null,
  formData: FormData,
): Promise<ActionResult> {
  const t = await getT();
  const restaurantId = String(formData.get("restaurant_id") ?? "");
  const placement = String(formData.get("placement") ?? "");
  const priority = Number(formData.get("priority") ?? 0);
  const startsAt = String(formData.get("starts_at") ?? "").trim();
  const endsAt = String(formData.get("ends_at") ?? "").trim();

  if (restaurantId === "" || placement === "" || startsAt === "") {
    return { ok: false, message: t("action.promotionFields") };
  }

  // Typed in Kinshasa time (audits AP-15, G-164).
  const startsIso = fromKinshasaInput(startsAt);
  const endsIso = endsAt === "" ? null : fromKinshasaInput(endsAt);

  // A bad date is a form message, not a crash (audit NF-146).
  if (startsIso === null || (endsAt !== "" && endsIso === null)) {
    return { ok: false, message: t("action.promotionDates") };
  }

  try {
    const body = { restaurant_id: restaurantId, placement, priority, starts_at: startsIso, ends_at: endsIso };
    await api("/admin/promotions", {
      method: "POST",
      body,
      idempotencyKey: keyFor("promotions", body),
    });
  } catch (error) {
    return await failure(error, t("action.promotionCreateFailed"));
  }

  revalidatePath("/promotions");

  return { ok: true, message: t("action.promotionCreated") };
}

/**
 * Send a finished order out to drivers.
 *
 * Dispatch does not start on its own when a kitchen marks an order ready, so
 * this is a real operator action rather than a convenience: without it a
 * finished order waits on a counter and nothing in the platform says so.
 */
export async function dispatchOrder(
  _state: ActionResult | null,
  formData: FormData,
): Promise<ActionResult> {
  const t = await getT();
  const order = String(formData.get("order") ?? "");
  const reference = String(formData.get("reference") ?? "this order");

  if (order === "") return { ok: false, message: t("action.noOrder") };

  let offers: number;

  try {
    const result = await api<{ offers: number }>(`/admin/orders/${order}/dispatch`, {
      method: "POST",
      idempotencyKey: keyFor(`dispatch/${order}`),
    });

    offers = result.offers;
  } catch (error) {
    return await failure(error, t("action.dispatchFailed"));
  }

  /*
   * Zero offers is not a failure, it is the answer: dispatch ran and found
   * nobody. Saying "dispatched" there would send an operator away satisfied
   * while the order sat exactly where it was.
   *
   * And nothing is revalidated in that case, deliberately. Revalidating
   * re-renders the page, which replaces this component and takes the message
   * with it - fine when the row itself disappears and that is the
   * confirmation, and exactly wrong when the row stays and the only sign that
   * anything happened was the sentence explaining why it did not work.
   */
  if (offers === 0) {
    return {
      ok: false,
      message: t("action.dispatchNobody", { reference }),
    };
  }

  revalidatePath("/deliveries");
  revalidatePath("/");

  return {
    ok: true,
    message: t("action.dispatched", { reference, count: offers }),
  };
}

/**
 * Stop or restore an account (audit NF-006): suspend, reinstate, sign out
 * everywhere, or reset two-step login. Every one needs a reason, which the
 * API records in the audit log.
 */
export async function accountAction(_state: ActionResult | null, formData: FormData): Promise<ActionResult> {
  const t = await getT();
  const user = String(formData.get("user") ?? "");
  const action = String(formData.get("action") ?? "");
  const reason = String(formData.get("reason") ?? "").trim();
  const paths: Record<string, string> = {
    suspend: "suspend",
    reinstate: "reinstate",
    signout: "sign-out-everywhere",
    reset2fa: "two-factor/reset",
  };

  if (!/^[0-9a-f-]{36}$/i.test(user) || !(action in paths)) return { ok: false, message: t("accounts.failed") };
  if (reason.length < 3) return { ok: false, message: t("accounts.reasonNeeded") };

  try {
    await api(`/admin/accounts/${user}/${paths[action]}`, {
      method: "POST",
      body: { reason },
      idempotencyKey: keyFor(`account/${user}/${action}`, { reason }),
    });
  } catch (error) {
    return await failure(error, t("accounts.failed"));
  }

  revalidatePath("/accounts");
  // The same actions sit on a customer's page (G-129).
  revalidatePath("/customers", "layout");

  return { ok: true, message: t("accounts.done") };
}

/** Change a promotion's priority or dates (audit AP-13). */
export async function updatePromotion(
  _state: ActionResult | null,
  formData: FormData,
): Promise<ActionResult> {
  const t = await getT();
  const promotion = String(formData.get("promotion") ?? "");
  const priority = Number(formData.get("priority") ?? NaN);
  const startsAt = String(formData.get("starts_at") ?? "").trim();
  const endsAt = String(formData.get("ends_at") ?? "").trim();
  // What the boxes were filled with, so an untouched one is not sent back
  // rounded to the minute (G-164).
  const originalStarts = String(formData.get("original_starts_at") ?? "") || null;
  const originalEnds = String(formData.get("original_ends_at") ?? "") || null;
  const startsChanged = startsAt !== "" && !unchangedFromInput(startsAt, originalStarts);
  const endsChanged = !unchangedFromInput(endsAt, originalEnds);

  const startsIso = startsChanged ? fromKinshasaInput(startsAt) : undefined;
  const endsIso = endsAt === "" ? null : fromKinshasaInput(endsAt);

  if (startsIso === null || (endsAt !== "" && endsIso === null) || !Number.isInteger(priority)) {
    return { ok: false, message: t("action.promotionDates") };
  }

  try {
    const body = {
      priority,
      ...(startsIso ? { starts_at: startsIso } : {}),
      ...(endsChanged ? { ends_at: endsIso } : {}),
    };
    await api(`/admin/promotions/${promotion}`, { method: "PATCH", body });
  } catch (error) {
    return await failure(error, t("action.promotionFailed"));
  }

  revalidatePath("/promotions");

  return { ok: true, message: t("action.promotionDone") };
}

/** Turn a feature on or off for everyone, or back to its rollout (audit AP-13). */
export async function setFeatureOverride(
  _state: ActionResult | null,
  formData: FormData,
): Promise<ActionResult> {
  const t = await getT();
  const feature = String(formData.get("feature") ?? "");
  const choice = String(formData.get("override") ?? "");
  const reason = String(formData.get("reason") ?? "").trim();
  // One city's switch (tracker G-124), or the switch for everyone.
  const city = String(formData.get("city") ?? "");

  if (reason.length < 3) return { ok: false, message: t("features.reasonNeeded") };

  try {
    const body = { override: choice === "on" || choice === "off" ? choice : null, reason };
    await api(city === "" ? `/admin/features/${feature}` : `/admin/features/${feature}/cities/${city}`, { method: "PUT", body });
  } catch (error) {
    return await failure(error, t("features.failed"));
  }

  revalidatePath("/features");

  return { ok: true, message: t("features.saved") };
}

