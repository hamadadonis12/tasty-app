"use server";

import { randomUUID } from "node:crypto";

import { cookies } from "next/headers";
import { redirect } from "next/navigation";
import { cache } from "react";

import { ApiError, SESSION_COOKIE, api } from "./api";
import { getT } from "./i18n/server";
import type { Me } from "./types";

/**
 * Signing in, with the token kept in an httpOnly cookie, exactly as on the
 * restaurant portal: hub computers are shared, and a token readable by page
 * scripts leaves with the first one that should not be there.
 */
export type SignInState = { error: string | null; needsCode?: boolean };

const CHALLENGE_COOKIE = "tastylife_fleet_2fa";

/** This browser as the API recognises a device (NF-150): strangers' failed tries do not lock it out. */
const BROWSER_COOKIE = "tastylife_fleet_browser";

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
  const t = await getT();

  if (identifier === "" || password === "") return { error: t("login.enterBoth") };

  let token: string;

  try {
    const result = await api<{ token?: string; two_factor_required?: boolean; challenge?: string }>("/auth/login", {
      method: "POST",
      body: { identifier, password, device_name: `fleet-portal:${randomUUID()}`, device: await thisBrowser() },
      token: "",
    });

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
    return { error: error instanceof ApiError ? error.message : t("common.unreachable") };
  }

  // Only fleet logins: anyone else is told so here, not on every page.
  try {
    await api<Me>("/fleet/me", { token });
  } catch (error) {
    await api("/auth/logout", { method: "POST", token }).catch(() => undefined);
    return { error: error instanceof ApiError && error.code === "FORBIDDEN" ? error.message || t("login.denied") : t("login.denied") };
  }

  await startSession(token);
  redirect("/");
}

export async function answerTwoFactor(_state: SignInState, formData: FormData): Promise<SignInState> {
  const t = await getT();
  const code = String(formData.get("code") ?? "").trim();
  const store = await cookies();
  const challenge = store.get(CHALLENGE_COOKIE)?.value;

  if (!challenge) redirect("/login?session=expired");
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
      if (error.code === "UNAUTHENTICATED") {
        store.delete({ name: CHALLENGE_COOKIE, path: "/login" });
        redirect("/login?session=expired");
      }
      const detail = (error.details.code as string[] | undefined)?.[0];
      return { error: detail ?? error.message, needsCode: true };
    }
    return { error: t("common.unreachable"), needsCode: true };
  }

  store.delete({ name: CHALLENGE_COOKIE, path: "/login" });
  await startSession(token);
  redirect("/");
}

async function startSession(token: string): Promise<void> {
  (await cookies()).set(SESSION_COOKIE, token, {
    httpOnly: true,
    sameSite: "lax",
    path: "/",
    secure: process.env.NODE_ENV === "production",
    // The API's own token lasts 12 hours for fleet logins.
    maxAge: 60 * 60 * 12,
  });
}

export async function signOut(): Promise<void> {
  const store = await cookies();
  const token = store.get(SESSION_COOKIE)?.value;

  if (token) {
    await api("/auth/logout", { method: "POST", token }).catch(() => undefined);
  }

  store.delete(SESSION_COOKIE);
  redirect("/login");
}

/** The signed-in person and their fleet; once per request. Sends a stranger to sign in. */
export const currentFleet = cache(async (): Promise<Me> => {
  const store = await cookies();
  if (!store.get(SESSION_COOKIE)?.value) redirect("/login");

  try {
    return await api<Me>("/fleet/me");
  } catch (error) {
    if (error instanceof ApiError && error.code === "FORBIDDEN") redirect("/signout?reason=denied");
    throw error;
  }
});
