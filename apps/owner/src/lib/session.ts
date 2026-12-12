"use server";

import { randomUUID } from "node:crypto";

import { cookies } from "next/headers";
import { cache } from "react";
import { redirect } from "next/navigation";

import { ApiError, BRANCH_COOKIE, SESSION_COOKIE, api } from "./api";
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
export type SignInState = { error: string | null; needsCode?: boolean };

/** Holds the two-step challenge between the password and the code (audit OP-10). */
const CHALLENGE_COOKIE = "tastylife_owner_2fa";

/*
 * This browser, as the API recognises a device (tracker NF-150): a random id
 * kept for a year in an httpOnly cookie that only the sign-in page receives,
 * and sent with every sign-in. Once someone has signed in here, strangers'
 * failed tries at their account - even from the same carrier network - no
 * longer keep this browser waiting or locked out. It identifies the browser,
 * not the person, so signing out keeps it.
 */
const BROWSER_COOKIE = "tastylife_owner_browser";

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
    const result = await api<{ token?: string; user?: { name: string }; two_factor_required?: boolean; challenge?: string }>("/auth/login", {
      method: "POST",
      // One name per sign-in, so signing in on a second browser does not
      // end the first session (audit OP-03).
      body: { identifier, password, device_name: `owner-portal:${randomUUID()}`, device: await thisBrowser() },
      token: "",
    });

    /*
     * Two-step login is on (audit OP-10): such accounts could not sign in
     * here at all. The password earned a challenge, kept in an httpOnly
     * cookie for the five minutes the server allows, while the page asks
     * for the code.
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
      // The backend's own sentence. It already distinguishes a wrong password
      // from a suspended account, and rewording it here would mean keeping two
      // versions of the same truth.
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

  if (!challenge) redirect("/login?expired=1");
  if (code === "") return { error: t("login.enterCode"), needsCode: true };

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
      // An expired or used-up challenge means starting again from the password.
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
    // Not `secure`: the demo runs on http://localhost, and a secure cookie
    // would simply never be sent. A deployment must set it.
    secure: process.env.NODE_ENV === "production",
    maxAge: 60 * 60 * 12,
  });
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
  const choice = pickBranch(restaurants, store.get(BRANCH_COOKIE)?.value);

  // Named in the reader's language (audit NF-131).
  if (choice.isAll) return { ...choice, name: (await getT())("branch.allHeading") };
  if (choice.id === "") return { ...choice, name: (await getT())("branch.none") };

  return choice;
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

type Me = { name?: string; role_label?: string; permissions?: string[] };

// One /auth/me per page, shared by the permissions and the top bar's name.
const loadMe = cache(async (): Promise<Me | null> => {
  try {
    const result = await api<{ user: Me }>("/auth/me");
    return result.user;
  } catch {
    return null;
  }
});

const loadPermissions = cache(async (): Promise<string[] | null> => {
  const me = await loadMe();
  return me === null ? null : (me.permissions ?? []);
});

/** The signed-in person's name and role, for the top bar. Null when unreadable. */
export async function myProfile(): Promise<{ name: string; role: string } | null> {
  const me = await loadMe();
  return me === null ? null : { name: me.name ?? "", role: me.role_label ?? "" };
}

/**
 * What the signed-in person may do, as the API enforces it (audit OP-06).
 *
 * Used to hide controls a person cannot use - staff were shown owner-only
 * pages and today's revenue. Null when it could not be read: then nothing is
 * hidden, and the API still refuses what is not allowed.
 */
export async function myPermissions(): Promise<string[] | null> {
  return loadPermissions();
}
