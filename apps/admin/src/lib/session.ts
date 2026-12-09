"use server";

import { randomUUID } from "node:crypto";

import { cookies } from "next/headers";
import { redirect } from "next/navigation";

import { ApiError, SESSION_COOKIE, api } from "./api";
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
export type SignInState = { error: string | null; needsCode?: boolean };

/** Holds the two-factor challenge between the password and the code. */
const CHALLENGE_COOKIE = "tastylife_admin_2fa";

/*
 * This browser, as the API recognises a device (tracker NF-150): a random id
 * kept for a year in an httpOnly cookie that only the sign-in page receives,
 * and sent with every sign-in. Once someone has signed in here, strangers'
 * failed tries at their account - even from the same carrier network - no
 * longer keep this browser waiting or locked out. It identifies the browser,
 * not the person, so signing out keeps it.
 */
const BROWSER_COOKIE = "tastylife_admin_browser";

async function thisBrowser(): Promise<{ install_id: string; platform: "web" }> {
  const store = await cookies();
  let id = store.get(BROWSER_COOKIE)?.value ?? "";

  if (!/^[A-Za-z0-9_-]{8,64}$/.test(id)) {
    id = randomUUID();
    store.set(BROWSER_COOKIE, id, {
      httpOnly: true,
      sameSite: "strict",
      path: "/login",
      secure: process.env.NODE_ENV === "production",
      maxAge: 60 * 60 * 24 * 365,
    });
  }

  return { install_id: id, platform: "web" };
}

export async function signIn(_state: SignInState, formData: FormData): Promise<SignInState> {
  const identifier = String(formData.get("identifier") ?? "").trim();
  const password = String(formData.get("password") ?? "");

  if (identifier === "" || password === "") {
    return { error: (await getT())("login.enterBoth") };
  }

  let token: string;

  try {
    const result = await api<{ token?: string; user?: AdminUser; two_factor_required?: boolean; challenge?: string }>(
      "/auth/login",
      {
        method: "POST",
        // One name per sign-in, so signing in on a second browser does not
        // end the first session (audit AP-04).
        body: { identifier, password, device_name: `admin-console:${randomUUID()}`, device: await thisBrowser() },
        token: "",
      },
    );

    /*
     * Two-factor is on: the password earned a challenge, not a session. It
     * waits in an httpOnly cookie for five minutes - the same lifetime the
     * server gives it - while the page asks for the code.
     */
    if (result.two_factor_required && result.challenge) {
      (await cookies()).set(CHALLENGE_COOKIE, result.challenge, {
        httpOnly: true,
        sameSite: "strict",
        path: "/login",
        secure: process.env.NODE_ENV === "production",
        maxAge: 300,
      });

      return { error: null, needsCode: true };
    }

    token = result.token ?? "";
  } catch (error) {
    if (error instanceof ApiError) {
      // The backend's own sentence: it already separates a wrong password from
      // a suspended account, and a second wording here would drift from it.
      return { error: error.message };
    }

    return { error: (await getT())("login.unreachable") };
  }

  await startSession(token);
  redirect("/");
}

/** The second step: a code from the authenticator app, or a recovery code. */
export async function answerTwoFactor(_state: SignInState, formData: FormData): Promise<SignInState> {
  const t = await getT();
  const code = String(formData.get("code") ?? "").trim();
  const store = await cookies();
  const challenge = store.get(CHALLENGE_COOKIE)?.value;

  if (!challenge) {
    redirect("/login?expired=1");
  }

  if (code === "") {
    return { error: t("login.enterCode"), needsCode: true };
  }

  let token: string;

  try {
    const result = await api<{ token: string }>("/auth/login/two-factor", {
      method: "POST",
      body: { challenge, code, device: await thisBrowser() },
      token: "",
    });
    token = result.token;
  } catch (error) {
    if (error instanceof ApiError) {
      // An expired or exhausted challenge means starting from the password,
      // on a fresh page so nothing of the old attempt lingers.
      if (error.code === "UNAUTHENTICATED") {
        store.delete({ name: CHALLENGE_COOKIE, path: "/login" });
        redirect("/login?expired=1");
      }
      const detail = (error.details.code as string[] | undefined)?.[0];
      return { error: detail ?? error.message, needsCode: true };
    }

    return { error: t("login.unreachable"), needsCode: true };
  }

  store.delete({ name: CHALLENGE_COOKIE, path: "/login" });
  await startSession(token);
  redirect("/");
}

async function startSession(token: string): Promise<void> {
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
