"use server";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";

/**
 * "Show number": a customer's or driver's full phone number, asked for on
 * request. The console's pages show phone numbers masked; the API answers
 * with the full number only to administrators allowed to see it
 * (admin.contact.reveal) and writes every look to the audit trail.
 *
 * A server action like the rest of the console, so the session stays on
 * the server; it returns a sentence instead of throwing.
 */
export type RevealResult = { ok: boolean; phone: string | null; message: string };

export type RevealTarget = "order" | "customer" | "driver" | "restaurant_owner";

const PATHS: Record<RevealTarget, (id: string) => string> = {
  order: (id) => `/admin/orders/${id}/customer-phone`,
  customer: (id) => `/admin/customers/${id}/phone`,
  driver: (id) => `/admin/drivers/${id}/phone`,
  restaurant_owner: (id) => `/admin/restaurants/${id}/owner-phone`,
};

function isTarget(value: string): value is RevealTarget {
  return value === "order" || value === "customer" || value === "driver" || value === "restaurant_owner";
}

export async function revealPhone(_state: RevealResult | null, form: FormData): Promise<RevealResult> {
  const t = await getT();
  const target = String(form.get("target") ?? "");
  const id = String(form.get("id") ?? "");

  if (!isTarget(target) || !/^[0-9a-f-]{36}$/i.test(id)) {
    return { ok: false, phone: null, message: t("contact.revealFailed") };
  }

  try {
    const { phone } = await api<{ phone: string | null }>(PATHS[target](id), { method: "POST" });

    return phone === null ? { ok: false, phone: null, message: t("contact.noNumber") } : { ok: true, phone, message: "" };
  } catch (error) {
    return { ok: false, phone: null, message: error instanceof ApiError ? error.message : t("contact.revealFailed") };
  }
}
