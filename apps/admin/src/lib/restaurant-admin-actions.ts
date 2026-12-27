"use server";

import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";
import type { OperationResult } from "./operations-actions";

const uuid = (value: string): boolean => /^[0-9a-f-]{36}$/i.test(value);
const text = (form: FormData, name: string): string => String(form.get(name) ?? "").trim();

/**
 * A branch added by TastyLife for the restaurant (restaurant page, portal
 * redesign: "Add branch"). The owner then sets its hours and menu in their
 * portal. Latitude and longitude come from the pin on a map.
 */
export async function addBranch(_state: OperationResult | null, form: FormData): Promise<OperationResult> {
  const t = await getT();
  const restaurant = text(form, "restaurant");
  const lat = Number(text(form, "lat").replace(",", "."));
  const lng = Number(text(form, "lng").replace(",", "."));
  if (!uuid(restaurant)) return { ok: false, message: t("ops.failed") };
  if (!text(form, "name") || !text(form, "address")) return { ok: false, message: t("rsd.branchNeeds") };
  if (!Number.isFinite(lat) || !Number.isFinite(lng) || Math.abs(lat) > 90 || Math.abs(lng) > 180) return { ok: false, message: t("rsd.branchPin") };

  try {
    await api(`/admin/restaurants/${restaurant}/branches`, {
      method: "POST",
      body: { name: text(form, "name"), address: text(form, "address"), lat, lng, public_phone: text(form, "public_phone") || null },
    });
  } catch (error) {
    if (error instanceof ApiError) {
      const fields = Object.values(error.fieldErrors).flat();
      return { ok: false, message: fields.length > 0 ? fields.join(" ") : error.message };
    }
    return { ok: false, message: t("ops.failed") };
  }
  revalidatePath(`/restaurants/${restaurant}`);
  return { ok: true, message: t("rsd.branchAdded") };
}
