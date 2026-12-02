"use server";

import { randomUUID } from "node:crypto";

import { cookies } from "next/headers";
import { redirect } from "next/navigation";

import { ApiError, API_BASE_URL, BRANCH_COOKIE, SESSION_COOKIE, api } from "./api";
import { pickBranch } from "./branch";
import { getT } from "./i18n/server";
import type { Restaurant } from "./types";

/**
 * Sign in and keep the token where page scripts cannot read it.
 *
 * The token goes into an httpOnly cookie rather than localStorage. This portal
 * is used by kitchen staff on shared machines, and a bearer token readable by
 * any script on the page is a token that leaves with the first one that should
 * not be there.
 */
export async function signIn(
  _state: { error: string | null },
  formData: FormData,
): Promise<{ error: string | null }> {
  const identifier = String(formData.get("identifier") ?? "").trim();
  const password = String(formData.get("password") ?? "");

  if (identifier === "" || password === "") {
    return { error: (await getT())("login.enterBoth") };
  }

  let token: string;

  try {
    const result = await api<{ token: string; user: { name: string } }>("/auth/login", {
      method: "POST",
      // One name per sign-in, so signing in on a second browser does not
      // end the first session (audit OP-03).
      body: { identifier, password, device_name: `owner-portal:${randomUUID()}` },
      token: "",
    });

    token = result.token;
  } catch (error) {
    if (error instanceof ApiError) {
      // The backend's own sentence. It already distinguishes a wrong password
      // from a suspended account, and rewording it here would mean keeping two
      // versions of the same truth.
      return { error: error.message };
    }

    return { error: (await getT())("login.unreachable", { url: API_BASE_URL }) };
  }

  const store = await cookies();

  store.set(SESSION_COOKIE, token, {
    httpOnly: true,
    sameSite: "lax",
    path: "/",
    // Not `secure`: the demo runs on http://localhost, and a secure cookie
    // would simply never be sent. A deployment must set it.
    secure: process.env.NODE_ENV === "production",
    maxAge: 60 * 60 * 12,
  });

  redirect("/");
}

export async function signOut(): Promise<void> {
  const store = await cookies();
  const token = store.get(SESSION_COOKIE)?.value;

  if (token) {
    // Tell the backend, so the token stops working everywhere rather than just
    // being forgotten here.
    try {
      await api("/auth/logout", { method: "POST", token });
    } catch {
      // A logout that cannot reach the server still logs this browser out.
    }
  }

  store.delete(SESSION_COOKIE);
  store.delete(BRANCH_COOKIE);

  redirect("/login");
}

/** The restaurants this owner actually owns. Scoped by the backend. */
export async function ownedRestaurants(): Promise<Restaurant[]> {
  return api<Restaurant[]>("/owner/restaurants");
}

export async function requireSession(): Promise<void> {
  const store = await cookies();

  if (!store.get(SESSION_COOKIE)?.value) redirect("/login");
}

/**
 * The branch this owner is working on.
 *
 * Remembered in a cookie, and validated against what they own on every read -
 * the rule itself lives in {@link pickBranch} so it can be tested without a
 * request.
 */
export async function selectedBranch(restaurants: Restaurant[]) {
  const store = await cookies();

  return pickBranch(restaurants, store.get(BRANCH_COOKIE)?.value);
}

export async function chooseBranch(branchId: string): Promise<void> {
  const store = await cookies();

  store.set(BRANCH_COOKIE, branchId, {
    httpOnly: true,
    sameSite: "lax",
    path: "/",
    maxAge: 60 * 60 * 24 * 30,
  });
}
