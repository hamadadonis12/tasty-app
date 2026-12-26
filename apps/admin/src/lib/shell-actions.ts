"use server";

import { cookies } from "next/headers";
import { revalidatePath } from "next/cache";

import { api } from "./api";

/** The city the console shows (top bar), remembered on this computer for a year. */
const CITY_COOKIE = "tl_admin_city";

export type AdminSearch = {
  orders: { id: string; reference: string; restaurant: string | null; customer: string | null; status: string }[];
  customers: { id: string; name: string; phone: string | null }[];
  drivers: { id: string; name: string; phone: string | null }[];
  restaurants: { id: string; name: string; status: string }[];
};

const NOTHING: AdminSearch = { orders: [], customers: [], drivers: [], restaurants: [] };

/** The top bar's search. Fewer than 2 characters, or a failed request: nothing found. */
export async function searchConsole(query: string): Promise<AdminSearch> {
  const q = query.trim().slice(0, 100);
  if (q.length < 2) return NOTHING;
  try {
    return { ...NOTHING, ...(await api<AdminSearch>(`/admin/search?q=${encodeURIComponent(q)}`)) };
  } catch {
    return NOTHING;
  }
}

/** Choose the city ("" for every city the account may see). */
export async function chooseCity(city: string): Promise<void> {
  const store = await cookies();
  if (city === "" || !/^[0-9a-f-]{36}$/i.test(city)) {
    store.delete(CITY_COOKIE);
  } else {
    store.set(CITY_COOKIE, city, { httpOnly: true, sameSite: "lax", path: "/", maxAge: 60 * 60 * 24 * 365 });
  }
  revalidatePath("/", "layout");
}
