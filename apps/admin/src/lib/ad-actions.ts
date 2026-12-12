"use server";

import { createHash, randomUUID } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import type { MessageKey } from "./i18n/messages";
import { PLACEMENTS, TARGET_TYPES } from "./ad-types";
import { fromKinshasaInput, unchangedFromInput } from "./kinshasa-time";

/**
 * Restaurant cover photos and logos, and promoted banners ("ads") in the
 * customer app (owner request, like HungerStation).
 *
 * Server actions, like the console's others: the administrator's token stays
 * on this server, and each returns a sentence for the form instead of
 * throwing. The type and size of a picture are checked here, so a wrong file
 * is refused at once; the API checks them again, with the shape and the
 * minimum size.
 */
export type AdResult = { ok: boolean; message: string };

const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();
const uuid = (value: string): boolean => /^[0-9a-f-]{36}$/i.test(value);

const PICTURE_TYPES = ["image/jpeg", "image/png", "image/webp"];
const PICTURE_MAX_BYTES = 5 * 1024 * 1024;

async function refuse(key: MessageKey): Promise<AdResult> {
  return { ok: false, message: (await getT())(key) };
}

async function failure(error: unknown): Promise<AdResult> {
  if (error instanceof ApiError) {
    const fields = Object.values(error.fieldErrors).flat();
    return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
  }

  return { ok: false, message: (await getT())("ops.failed") };
}

/** The picture from the form; null when none was chosen; or why it cannot go. */
function picture(form: FormData): Blob | null | MessageKey {
  const file = form.get("image");
  if (!(file instanceof Blob) || file.size === 0) return null;
  if (!PICTURE_TYPES.includes(file.type)) return "ads.wrongType";
  if (file.size > PICTURE_MAX_BYTES) return "ads.tooBig";
  return file;
}

/** One key per form: a double click creates one banner (see partner-actions.ts). */
function keyFor(form: FormData, what: string): string {
  const sent = text(form, "form_id");
  const action = /^[A-Za-z0-9-]{8,64}$/.test(sent) ? sent : randomUUID();
  return createHash("sha256").update(`${what}|${action}`).digest("hex").slice(0, 64);
}

async function send(path: string, method: string, body: unknown, done: MessageKey, pages: string[], key?: string): Promise<AdResult> {
  try {
    await api(path, { method, body, ...(key ? { idempotencyKey: key } : {}) });
  } catch (error) {
    return await failure(error);
  }

  for (const page of pages) revalidatePath(page);
  return { ok: true, message: (await getT())(done) };
}

// --- Restaurant cover photo and logo ---------------------------------------------

export async function uploadRestaurantPicture(_s: AdResult | null, form: FormData): Promise<AdResult> {
  const restaurant = text(form, "restaurant");
  const kind = text(form, "kind");
  if (!uuid(restaurant) || (kind !== "cover" && kind !== "logo")) return refuse("ops.failed");

  const file = picture(form);
  if (file === null) return refuse("ads.choosePicture");
  if (typeof file === "string") return refuse(file);

  const upload = new FormData();
  upload.set("image", file);

  return send(`/admin/restaurants/${restaurant}/images/${kind}`, "POST", upload, "pictures.saved", [`/restaurants/${restaurant}`]);
}

export async function removeRestaurantPicture(_s: AdResult | null, form: FormData): Promise<AdResult> {
  const restaurant = text(form, "restaurant");
  const kind = text(form, "kind");
  if (!uuid(restaurant) || (kind !== "cover" && kind !== "logo")) return refuse("ops.failed");

  return send(`/admin/restaurants/${restaurant}/images/${kind}`, "DELETE", undefined, "pictures.removed", [`/restaurants/${restaurant}`]);
}

export async function uploadBranchCover(_s: AdResult | null, form: FormData): Promise<AdResult> {
  const restaurant = text(form, "restaurant");
  const branch = text(form, "branch");
  if (!uuid(restaurant) || !uuid(branch)) return refuse("ops.failed");

  const file = picture(form);
  if (file === null) return refuse("ads.choosePicture");
  if (typeof file === "string") return refuse(file);

  const upload = new FormData();
  upload.set("image", file);

  return send(`/admin/branches/${branch}/cover`, "POST", upload, "pictures.saved", [`/restaurants/${restaurant}`]);
}

export async function removeBranchCover(_s: AdResult | null, form: FormData): Promise<AdResult> {
  const restaurant = text(form, "restaurant");
  const branch = text(form, "branch");
  if (!uuid(restaurant) || !uuid(branch)) return refuse("ops.failed");

  return send(`/admin/branches/${branch}/cover`, "DELETE", undefined, "pictures.removed", [`/restaurants/${restaurant}`]);
}

// --- Promoted banners ---------------------------------------------------------------

/**
 * The banner's fields from the form. Only the target field that goes with
 * the chosen type is sent; city and zone lists are sent as given (none
 * means everywhere).
 */
function bannerFields(form: FormData): Record<string, string | string[]> | MessageKey {
  const title = text(form, "title");
  const placement = text(form, "placement");
  const targetType = text(form, "target_type");
  const startsAt = fromKinshasaInput(text(form, "starts_at"));
  const endsRaw = text(form, "ends_at");
  const endsAt = endsRaw === "" ? null : fromKinshasaInput(endsRaw);
  const position = text(form, "position") || "0";

  if (title.length < 2) return "ads.needTitle";
  if (!(PLACEMENTS as readonly string[]).includes(placement)) return "ads.needPlacement";
  if (!(TARGET_TYPES as readonly string[]).includes(targetType)) return "ads.needTarget";
  if (startsAt === null || (endsRaw !== "" && endsAt === null)) return "ads.badDates";
  if (endsAt !== null && endsAt <= startsAt) return "ads.badDates";
  if (!/^\d{1,4}$/.test(position)) return "ads.badPosition";
  if (placement === "picked_for_you" && targetType !== "restaurant") return "ads.pickedNeedsRestaurant";

  const fields: Record<string, string | string[]> = {
    title,
    placement,
    target_type: targetType,
    starts_at: startsAt,
    position,
    city_ids: form.getAll("city_ids").map(String).filter(uuid),
    zone_ids: form.getAll("zone_ids").map(String).filter(uuid),
  };
  if (endsAt !== null) fields.ends_at = endsAt;

  const target: Record<string, [string, MessageKey]> = {
    restaurant: ["target_restaurant_id", "ads.needRestaurant"],
    dish: ["target_item_id", "ads.needDish"],
    cuisine: ["target_cuisine", "ads.needCuisine"],
    promo_code: ["target_promo_code", "ads.needPromoCode"],
    app_link: ["target_app_path", "ads.needScreen"],
  };
  const [field, missing] = target[targetType];
  const value = text(form, field);
  if (value === "") return missing;
  fields[field] = value;
  if (targetType === "dish") {
    const restaurant = text(form, "target_restaurant_id");
    if (!uuid(restaurant)) return "ads.needRestaurant";
    fields.target_restaurant_id = restaurant;
  }

  return fields;
}

export async function createBanner(_s: AdResult | null, form: FormData): Promise<AdResult> {
  const fields = bannerFields(form);
  if (typeof fields === "string") return refuse(fields);

  const file = picture(form);
  if (typeof file === "string") return refuse(file);
  if (file === null && fields.placement === "home_carousel") return refuse("ads.carouselNeedsPicture");

  const upload = new FormData();
  for (const [name, value] of Object.entries(fields)) {
    if (Array.isArray(value)) value.forEach((one) => upload.append(`${name}[]`, one));
    else upload.set(name, value);
  }
  upload.set("active", form.get("active") === "on" || form.get("active") === "1" ? "1" : "0");
  if (file !== null) upload.set("image", file);

  return send("/admin/ads", "POST", upload, "ads.created", ["/ads"], keyFor(form, "ads"));
}

export async function updateBanner(_s: AdResult | null, form: FormData): Promise<AdResult> {
  const id = text(form, "id");
  if (!uuid(id)) return refuse("ops.failed");

  const fields = bannerFields(form);
  if (typeof fields === "string") return refuse(fields);

  // An untouched box is not sent: it holds minutes only, and sending it back
  // would move a start of 10:00:45 to 10:00 on every save (as G-164 for
  // promotions). A cleared end date means "no end".
  const body: Record<string, unknown> = { ...fields };
  if (unchangedFromInput(text(form, "starts_at"), text(form, "original_starts_at") || null)) delete body.starts_at;
  if (unchangedFromInput(text(form, "ends_at"), text(form, "original_ends_at") || null)) delete body.ends_at;
  else if (!("ends_at" in body)) body.ends_at = null;

  return send(`/admin/ads/${id}`, "PATCH", body, "ads.saved", ["/ads", `/ads/${id}`]);
}

export async function setBannerActive(_s: AdResult | null, form: FormData): Promise<AdResult> {
  const id = text(form, "id");
  const active = text(form, "active");
  if (!uuid(id) || (active !== "1" && active !== "0")) return refuse("ops.failed");

  return send(`/admin/ads/${id}`, "PATCH", { active: active === "1" }, active === "1" ? "ads.resumed" : "ads.pausedDone", ["/ads", `/ads/${id}`]);
}

export async function replaceBannerImage(_s: AdResult | null, form: FormData): Promise<AdResult> {
  const id = text(form, "id");
  if (!uuid(id)) return refuse("ops.failed");

  const file = picture(form);
  if (file === null) return refuse("ads.choosePicture");
  if (typeof file === "string") return refuse(file);

  const upload = new FormData();
  upload.set("image", file);

  return send(`/admin/ads/${id}/image`, "POST", upload, "ads.saved", ["/ads", `/ads/${id}`]);
}

export async function deleteBanner(_s: AdResult | null, form: FormData): Promise<AdResult> {
  const id = text(form, "id");
  if (!uuid(id)) return refuse("ops.failed");

  return send(`/admin/ads/${id}`, "DELETE", undefined, "ads.deleted", ["/ads"]);
}

/** A restaurant's dishes, for a banner that opens one. Empty when they cannot be read. */
export async function dishesFor(restaurantId: string): Promise<{ id: string; name: string }[]> {
  if (!uuid(restaurantId)) return [];
  try {
    return await api<{ id: string; name: string }[]>(`/admin/ads/dishes?restaurant_id=${encodeURIComponent(restaurantId)}`);
  } catch {
    return [];
  }
}
