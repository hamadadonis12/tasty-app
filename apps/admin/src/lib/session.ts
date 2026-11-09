"use server";

import { cookies } from "next/headers";
import { redirect } from "next/navigation";

import { ApiError, API_BASE_URL, SESSION_COOKIE, api } from "./api";
import { getT } from "./i18n/server";
import type { AdminUser } from "./types";

/**
 * Sign in and keep the token where page scripts cannot read it.
 *
 * httpOnly, so no script on the page can lift it. This console can suspend a
 * restaurant and cancel a delivery that is already on the road; a token in
 * localStorage is one XSS away from doing all of that under somebody else's
 * name, and the audit trail would name the administrator, not the attacker.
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
    const result = await api<{ token: string; user: AdminUser }>("/auth/login", {
      method: "POST",
      body: { identifier, password, device_name: "admin-console" },
      token: "",
    });

    token = result.token;
  } catch (error) {
    if (error instanceof ApiError) {
      // The backend's own sentence: it already separates a wrong password from
      // a suspended account, and a second wording here would drift from it.
      return { error: error.message };
    }

    return { error: (await getT())("login.unreachable", { url: API_BASE_URL }) };
  }

  const store = await cookies();

  store.set(SESSION_COOKIE, token, {
    httpOnly: true,
    sameSite: "lax",
    path: "/",
    // Not `secure`: the demo runs on http://localhost, where a secure cookie
    // would simply never be sent. A deployment must set it.
    secure: process.env.NODE_ENV === "production",
    // Shorter than the owner portal's. This console holds the destructive
    // powers, so an unattended machine stops being signed in sooner.
    maxAge: 60 * 60 * 4,
  });

  redirect("/");
}

export async function signOut(): Promise<void> {
  const store = await cookies();
  const token = store.get(SESSION_COOKIE)?.value;

  if (token) {
    // Tell the backend, so the token stops working everywhere rather than only
    // being forgotten by this browser.
    try {
      await api("/auth/logout", { method: "POST", token });
    } catch {
      // A logout that cannot reach the server still logs this browser out.
    }
  }

  store.delete(SESSION_COOKIE);

  redirect("/login");
}

export async function requireSession(): Promise<void> {
  const store = await cookies();

  if (!store.get(SESSION_COOKIE)?.value) redirect("/login");
}

/**
 * Who is signed in, as the backend sees them.
 *
 * Read from the API rather than decoded from the token: the permission list
 * shown in the header is the one actually being enforced, so a page cannot
 * claim an ability the server would refuse.
 */
export async function currentUser(): Promise<AdminUser | null> {
  try {
    const result = await api<{ user: AdminUser }>("/auth/me");
    return result.user;
  } catch {
    return null;
  }
}
