"use server";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";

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
  const driver = String(formData.get("driver") ?? "");
  const decision = String(formData.get("decision") ?? "");
  const reason = String(formData.get("reason") ?? "").trim();

  if (driver === "" || decision === "") {
    return { ok: false, message: "Choose a decision." };
  }

  if (decision !== "approved" && reason === "") {
    // The backend requires one; asking here saves a round trip and says why.
    return { ok: false, message: "Give a reason. The driver is told what it says." };
  }

  try {
    await api(`/admin/drivers/${driver}/kyc`, {
      method: "POST",
      body: { decision, reason: reason === "" ? null : reason },
    });
  } catch (error) {
    return failure(error, "Could not record that decision.");
  }

  revalidatePath("/drivers");
  revalidatePath(`/drivers/${driver}`);

  return { ok: true, message: `Driver marked ${decision}.` };
}

/** Activate, suspend or return a restaurant to pending. */
export async function changeRestaurantStatus(
  _state: ActionResult | null,
  formData: FormData,
): Promise<ActionResult> {
  const restaurant = String(formData.get("restaurant") ?? "");
  const status = String(formData.get("status") ?? "");
  const reason = String(formData.get("reason") ?? "").trim();

  if (restaurant === "" || status === "") {
    return { ok: false, message: "Choose a status." };
  }

  if (status !== "active" && reason === "") {
    return {
      ok: false,
      message: "Give a reason. Suspending a restaurant stops its orders immediately.",
    };
  }

  try {
    await api(`/admin/restaurants/${restaurant}/status`, {
      method: "POST",
      body: { status, reason: reason === "" ? null : reason },
    });
  } catch (error) {
    return failure(error, "Could not change that status.");
  }

  revalidatePath("/restaurants");
  revalidatePath(`/restaurants/${restaurant}`);

  return { ok: true, message: `Restaurant is now ${status}.` };
}

/** Invite an owner onto a restaurant. */
export async function createOwner(
  _state: ActionResult | null,
  formData: FormData,
): Promise<ActionResult> {
  const name = String(formData.get("name") ?? "").trim();
  const email = String(formData.get("email") ?? "").trim();
  const restaurantId = String(formData.get("restaurant_id") ?? "");

  if (name === "" || email === "" || restaurantId === "") {
    return { ok: false, message: "Name, email and restaurant are all required." };
  }

  let invited: boolean;

  try {
    const result = await api<{ invitation_sent: boolean }>("/admin/owners", {
      method: "POST",
      body: { name, email, restaurant_id: restaurantId },
    });

    invited = result.invitation_sent;
  } catch (error) {
    return failure(error, "Could not create that owner.");
  }

  revalidatePath(`/restaurants/${restaurantId}`);

  // The account exists either way. Whether they can get into it today depends
  // on the email, so say which happened rather than claiming success.
  return invited
    ? { ok: true, message: `${name} has been emailed a link to set their password.` }
    : {
        ok: false,
        message: `${name}'s account was created, but the invitation email could not be sent. They can use "Forgot your password?" on the sign-in page.`,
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
  const delivery = String(formData.get("delivery") ?? "");
  const reason = String(formData.get("reason") ?? "").trim();

  if (reason.length < 3) {
    return { ok: false, message: "Give a reason of at least three characters." };
  }

  try {
    await api(`/admin/deliveries/${delivery}/cancel`, { method: "POST", body: { reason } });
  } catch (error) {
    return failure(error, "Could not cancel that delivery.");
  }

  revalidatePath("/deliveries");
  revalidatePath(`/deliveries/${delivery}`);

  return { ok: true, message: "Delivery cancelled." };
}

/** Take a delivery off its driver and put it back to dispatch. */
export async function reassignDelivery(
  _state: ActionResult | null,
  formData: FormData,
): Promise<ActionResult> {
  const delivery = String(formData.get("delivery") ?? "");
  const reason = String(formData.get("reason") ?? "").trim();

  if (reason.length < 3) {
    return { ok: false, message: "Give a reason of at least three characters." };
  }

  try {
    await api(`/admin/deliveries/${delivery}/reassign`, { method: "POST", body: { reason } });
  } catch (error) {
    return failure(error, "Could not reassign that delivery.");
  }

  revalidatePath("/deliveries");
  revalidatePath(`/deliveries/${delivery}`);

  return { ok: true, message: "Delivery returned to dispatch." };
}

/** Pause, resume or stop a promotion. */
export async function changePromotionState(
  _state: ActionResult | null,
  formData: FormData,
): Promise<ActionResult> {
  const promotion = String(formData.get("promotion") ?? "");
  const state = String(formData.get("state") ?? "");
  const reason = String(formData.get("reason") ?? "").trim();

  try {
    await api(`/admin/promotions/${promotion}/state`, {
      method: "POST",
      body: { state, reason: reason === "" ? null : reason },
    });
  } catch (error) {
    return failure(error, "Could not change that promotion.");
  }

  revalidatePath("/promotions");

  return { ok: true, message: `Promotion ${state}.` };
}

/** Place a restaurant in a promoted slot. */
export async function createPromotion(
  _state: ActionResult | null,
  formData: FormData,
): Promise<ActionResult> {
  const restaurantId = String(formData.get("restaurant_id") ?? "");
  const placement = String(formData.get("placement") ?? "");
  const priority = Number(formData.get("priority") ?? 0);
  const startsAt = String(formData.get("starts_at") ?? "").trim();
  const endsAt = String(formData.get("ends_at") ?? "").trim();

  if (restaurantId === "" || placement === "" || startsAt === "") {
    return { ok: false, message: "Restaurant, placement and a start time are required." };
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
    return failure(error, "Could not create that promotion.");
  }

  revalidatePath("/promotions");

  return { ok: true, message: "Promotion created." };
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
  const order = String(formData.get("order") ?? "");
  const reference = String(formData.get("reference") ?? "this order");

  if (order === "") return { ok: false, message: "No order to dispatch." };

  let offers: number;

  try {
    const result = await api<{ offers: number }>(`/admin/orders/${order}/dispatch`, {
      method: "POST",
    });

    offers = result.offers;
  } catch (error) {
    return failure(error, "Could not dispatch that order.");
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
      message: `Dispatch ran for ${reference} and found no driver to offer it to. Check who is online with a position fresh enough for dispatch.`,
    };
  }

  revalidatePath("/deliveries");
  revalidatePath("/");

  return {
    ok: true,
    message: `${reference} offered to ${offers} driver${offers === 1 ? "" : "s"}.`,
  };
}
