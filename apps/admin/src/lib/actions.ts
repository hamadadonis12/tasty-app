"use server";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";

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

function failure(error: unknown, fallback: string): ActionResult {
  if (error instanceof ApiError) {
    const fields = Object.values(error.fieldErrors).flat();

    return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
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
    await api(`/admin/drivers/${driver}/kyc`, {
      method: "POST",
      body: { decision, reason: reason === "" ? null : reason },
    });
  } catch (error) {
    return failure(error, t("action.kycFailed"));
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
    await api(`/admin/restaurants/${restaurant}/status`, {
      method: "POST",
      body: { status, reason: reason === "" ? null : reason },
    });
  } catch (error) {
    return failure(error, t("action.statusFailed"));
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

  try {
    const result = await api<{ invitation_sent: boolean }>("/admin/owners", {
      method: "POST",
      body: { name, email, restaurant_id: restaurantId },
    });

    invited = result.invitation_sent;
  } catch (error) {
    return failure(error, t("action.ownerFailed"));
  }

  revalidatePath(`/restaurants/${restaurantId}`);

  // The account exists either way. Whether they can get into it today depends
  // on the email, so say which happened rather than claiming success.
  return invited
    ? { ok: true, message: t("action.ownerInvited", { name }) }
    : {
        ok: false,
        message: t("action.ownerNotEmailed", { name }),
      };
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
    await api(`/admin/deliveries/${delivery}/cancel`, { method: "POST", body: { reason } });
  } catch (error) {
    return failure(error, t("action.cancelFailed"));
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
    await api(`/admin/deliveries/${delivery}/reassign`, { method: "POST", body: { reason } });
  } catch (error) {
    return failure(error, t("action.reassignFailed"));
  }

  revalidatePath("/deliveries");
  revalidatePath(`/deliveries/${delivery}`);

  return { ok: true, message: t("action.reassignDone") };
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
    await api(`/admin/promotions/${promotion}/state`, {
      method: "POST",
      body: { state, reason: reason === "" ? null : reason },
    });
  } catch (error) {
    return failure(error, t("action.promotionFailed"));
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

  try {
    await api("/admin/promotions", {
      method: "POST",
      body: {
        restaurant_id: restaurantId,
        placement,
        priority,
        starts_at: new Date(startsAt).toISOString(),
        ends_at: endsAt === "" ? null : new Date(endsAt).toISOString(),
      },
    });
  } catch (error) {
    return failure(error, t("action.promotionCreateFailed"));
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
    });

    offers = result.offers;
  } catch (error) {
    return failure(error, t("action.dispatchFailed"));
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
