"use server";

import { randomUUID } from "node:crypto";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import type { MessageKey } from "./i18n/messages";

/**
 * Changes from the listing, menu extras and money pages (audits G-111,
 * G-125, G-110, G-123). Server actions: the session token stays on this
 * server, and each returns a message for the form instead of throwing.
 */
export type FormResult = { ok: boolean; message: string };

const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();
const uuid = (value: string): boolean => /^[0-9a-f-]{36}$/i.test(value);
const TIME = /^([01]\d|2[0-3]):[0-5]\d$/;

/** "9500" or "9 500,50" typed by an owner, as minor units. */
function minor(raw: string): number | null {
  const clean = raw.replace(/\s/g, "").replace(",", ".");
  if (!/^\d+(\.\d{1,2})?$/.test(clean)) return null;
  return Math.round(Number(clean) * 100);
}

async function send(path: string, method: string, body: unknown, revalidate: string[], key?: string): Promise<FormResult> {
  const t = await getT();

  try {
    await api(path, { method, body, ...(key ? { idempotencyKey: key } : {}) });
  } catch (error) {
    if (error instanceof ApiError) {
      const fields = Object.values(error.fieldErrors).flat();
      return { ok: false, message: fields[0] ?? error.message };
    }

    return { ok: false, message: t("common.genericFailure") };
  }

  for (const path of revalidate) revalidatePath(path);

  return { ok: true, message: t("extras.saved") };
}

async function refuse(key: MessageKey): Promise<FormResult> {
  return { ok: false, message: (await getT())(key) };
}

// --- Listing (G-111) ----------------------------------------------------------

export async function saveListing(_s: FormResult | null, form: FormData): Promise<FormResult> {
  const restaurant = text(form, "restaurant");
  if (!uuid(restaurant)) return refuse("common.genericFailure");

  return send(`/owner/restaurants/${restaurant}/profile`, "PUT", {
    cuisines: form.getAll("cuisines").map(String),
    tags: form.getAll("tags").map(String),
  }, ["/listing"]);
}

export async function saveStatusLook(_s: FormResult | null, form: FormData): Promise<FormResult> {
  const restaurant = text(form, "restaurant");
  const closed = text(form, "closed");
  const busy = text(form, "busy");
  if (!uuid(restaurant) || !["banner", "greyed"].includes(closed) || !["banner", "badge"].includes(busy)) return refuse("common.genericFailure");

  return send(`/owner/restaurants/${restaurant}/status-look`, "PUT", { closed, busy }, ["/listing"]);
}

export async function saveDistrict(_s: FormResult | null, form: FormData): Promise<FormResult> {
  const branch = text(form, "branch");
  if (!uuid(branch)) return refuse("common.genericFailure");

  return send(`/owner/branches/${branch}/district`, "PUT", { district_id: text(form, "district") || null }, ["/listing"]);
}

/**
 * The whole listing page in one save (portal redesign, Jan 2027): cuisines and
 * tags, how "closed" and "busy" look, and each branch's district. Each part
 * goes to its own endpoint; the first refusal is what the owner sees.
 */
export async function saveListingPage(_s: FormResult | null, form: FormData): Promise<FormResult> {
  const listing = await saveListing(null, form);
  if (!listing.ok) return listing;

  if (text(form, "closed") !== "" || text(form, "busy") !== "") {
    const look = await saveStatusLook(null, form);
    if (!look.ok) return look;
  }

  let last = listing;
  for (const branch of form.getAll("branch").map(String)) {
    if (!form.has(`district_${branch}`)) continue;
    const one = new FormData();
    one.set("branch", branch);
    one.set("district", text(form, `district_${branch}`));
    last = await saveDistrict(null, one);
    if (!last.ok) return last;
  }

  return last;
}

// --- Cover photo and logo (owner request, like HungerStation) ----------------

const PICTURE_TYPES = ["image/jpeg", "image/png", "image/webp"];
const PICTURE_MAX_BYTES = 5 * 1024 * 1024;

/**
 * The picture from the form, or the reason it cannot be sent. Type and size
 * are checked here so a wrong file is refused at once; the API checks them
 * again, and the shape and minimum size too.
 */
function picture(form: FormData): Blob | MessageKey {
  const file = form.get("image");
  if (!(file instanceof Blob) || file.size === 0) return "pictures.choose";
  if (!PICTURE_TYPES.includes(file.type)) return "pictures.wrongType";
  if (file.size > PICTURE_MAX_BYTES) return "pictures.tooBig";
  return file;
}

export async function uploadRestaurantPicture(_s: FormResult | null, form: FormData): Promise<FormResult> {
  const restaurant = text(form, "restaurant");
  const kind = text(form, "kind");
  if (!uuid(restaurant) || (kind !== "cover" && kind !== "logo")) return refuse("common.genericFailure");

  const file = picture(form);
  if (typeof file === "string") return refuse(file);

  const upload = new FormData();
  upload.set("image", file);

  return send(`/owner/restaurants/${restaurant}/images/${kind}`, "POST", upload, ["/listing"]);
}

export async function removeRestaurantPicture(_s: FormResult | null, form: FormData): Promise<FormResult> {
  const restaurant = text(form, "restaurant");
  const kind = text(form, "kind");
  if (!uuid(restaurant) || (kind !== "cover" && kind !== "logo")) return refuse("common.genericFailure");

  return send(`/owner/restaurants/${restaurant}/images/${kind}`, "DELETE", undefined, ["/listing"]);
}

export async function uploadBranchCover(_s: FormResult | null, form: FormData): Promise<FormResult> {
  const branch = text(form, "branch");
  if (!uuid(branch)) return refuse("common.genericFailure");

  const file = picture(form);
  if (typeof file === "string") return refuse(file);

  const upload = new FormData();
  upload.set("image", file);

  return send(`/owner/branches/${branch}/cover`, "POST", upload, ["/listing"]);
}

export async function removeBranchCover(_s: FormResult | null, form: FormData): Promise<FormResult> {
  const branch = text(form, "branch");
  if (!uuid(branch)) return refuse("common.genericFailure");

  return send(`/owner/branches/${branch}/cover`, "DELETE", undefined, ["/listing"]);
}

// --- Menu extras (G-125) ------------------------------------------------------

/**
 * Serving times typed as "Mon-Fri 07:00-11:00", one per line - or picked
 * days with one time range, which is what the form sends.
 */
export async function saveServingTimes(_s: FormResult | null, form: FormData): Promise<FormResult> {
  const branch = text(form, "branch");
  const target = text(form, "target");
  const id = text(form, "id");
  const starts = text(form, "starts_at");
  const ends = text(form, "ends_at");
  const days = form.getAll("days").map(Number).filter((d) => Number.isInteger(d) && d >= 0 && d <= 6);

  if (!uuid(branch) || !uuid(id) || (target !== "categories" && target !== "items")) return refuse("common.genericFailure");

  // No day ticked means "whenever the branch is open".
  if (days.length > 0 && (!TIME.test(starts) || !TIME.test(ends) || starts >= ends)) return refuse("extras.badTimes");

  return send(`/owner/branches/${branch}/menu/${target}/${id}/serving-times`, "PUT", {
    windows: days.map((weekday) => ({ weekday, starts_at: starts, ends_at: ends })),
  }, ["/menu-extras"]);
}

export async function saveMarks(_s: FormResult | null, form: FormData): Promise<FormResult> {
  const branch = text(form, "branch");
  const item = text(form, "item");
  if (!uuid(branch) || !uuid(item)) return refuse("common.genericFailure");

  return send(`/owner/branches/${branch}/menu/items/${item}`, "PATCH", {
    allergens: form.getAll("allergens").map(String),
    dietary: form.getAll("dietary").map(String),
  }, ["/menu-extras"]);
}

export async function addPhoto(_s: FormResult | null, form: FormData): Promise<FormResult> {
  const branch = text(form, "branch");
  const item = text(form, "item");
  const file = form.get("image");
  if (!uuid(branch) || !uuid(item)) return refuse("common.genericFailure");
  if (!(file instanceof Blob) || file.size === 0) return refuse("extras.choosePhoto");

  const upload = new FormData();
  upload.set("image", file);

  return send(`/owner/branches/${branch}/menu/items/${item}/photos`, "POST", upload, ["/menu-extras"]);
}

export async function removePhoto(_s: FormResult | null, form: FormData): Promise<FormResult> {
  const branch = text(form, "branch");
  const photo = text(form, "photo");
  if (!uuid(branch) || !uuid(photo)) return refuse("common.genericFailure");

  return send(`/owner/branches/${branch}/menu/photos/${photo}`, "DELETE", undefined, ["/menu-extras"]);
}

export async function saveCombo(_s: FormResult | null, form: FormData): Promise<FormResult> {
  const branch = text(form, "branch");
  const combo = text(form, "combo");
  const price = minor(text(form, "price"));
  const items = form.getAll("items").map(String).filter(uuid);

  if (!uuid(branch)) return refuse("common.genericFailure");
  if (price === null) return refuse("extras.badPrice");
  if (items.length < 2) return refuse("extras.twoDishes");

  const body = {
    name: text(form, "name"),
    description: text(form, "description") || null,
    price_centimes: price,
    items: items.map((item_id) => ({ item_id, quantity: 1 })),
    // The owner ticked "sell it at this price anyway" (staging report, S4).
    ...(text(form, "confirm_no_saving") === "1" ? { confirm_no_saving: true } : {}),
  };

  return uuid(combo)
    ? send(`/owner/branches/${branch}/menu/combos/${combo}`, "PATCH", body, ["/menu-extras"])
    : send(`/owner/branches/${branch}/menu/combos`, "POST", body, ["/menu-extras"]);
}

export async function setComboActive(_s: FormResult | null, form: FormData): Promise<FormResult> {
  const branch = text(form, "branch");
  const combo = text(form, "combo");
  if (!uuid(branch) || !uuid(combo)) return refuse("common.genericFailure");

  return send(`/owner/branches/${branch}/menu/combos/${combo}`, "PATCH", { active: text(form, "active") === "1" }, ["/menu-extras"]);
}

// --- Money (G-110, G-123) -----------------------------------------------------

export async function openDispute(_s: FormResult | null, form: FormData): Promise<FormResult> {
  const order = text(form, "order");
  if (!uuid(order)) return refuse("common.genericFailure");
  // TastyLife needs to know what happened (QA D11); the API refuses it too.
  if (text(form, "description").length < 3) return refuse("money.describeProblem");

  return send(`/owner/orders/${order}/disputes`, "POST", {
    reason_code: text(form, "reason_code"),
    description: text(form, "description"),
  }, ["/money", `/orders/${order}`], text(form, "key") || randomUUID());
}

export async function commentOnDispute(_s: FormResult | null, form: FormData): Promise<FormResult> {
  const dispute = text(form, "dispute");
  if (!uuid(dispute)) return refuse("common.genericFailure");
  if (text(form, "note") === "") return refuse("extras.writeSomething");

  // Added from the money page or the order's own page (QA D11).
  const order = text(form, "order");
  return send(`/owner/disputes/${dispute}/comments`, "POST", { note: text(form, "note") }, uuid(order) ? ["/money", `/orders/${order}`] : ["/money"]);
}
