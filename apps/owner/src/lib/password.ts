"use server";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";

export type PasswordState = { error: string | null; done: string | null };

/**
 * Ask for a reset link.
 *
 * The API answers the same whether or not the address has an account, and so
 * does this page - it never says "no such user", which would turn the form
 * into a way to find out who works at which restaurant.
 */
export async function requestReset(
  _state: PasswordState,
  formData: FormData,
): Promise<PasswordState> {
  const email = String(formData.get("email") ?? "").trim();

  const t = await getT();

  if (email === "") return { error: t("forgot.enterEmail"), done: null };

  try {
    const result = await api<{ message: string }>("/auth/password/forgot", {
      method: "POST",
      body: { email },
      token: "",
    });

    return { error: null, done: result.message };
  } catch (error) {
    return {
      error: error instanceof ApiError ? error.message : t("common.unreachable"),
      done: null,
    };
  }
}

/**
 * Set a password from an emailed link - an invitation or a reset.
 *
 * The token and address arrive in the link and are posted straight back; the
 * page never decides whether they are valid, the API does.
 */
export async function setPassword(
  _state: PasswordState,
  formData: FormData,
): Promise<PasswordState> {
  const password = String(formData.get("password") ?? "");
  const confirmation = String(formData.get("password_confirmation") ?? "");

  const t = await getT();

  if (password !== confirmation) {
    return { error: t("setPassword.mismatch"), done: null };
  }

  try {
    const result = await api<{ message: string }>("/auth/password/reset", {
      method: "POST",
      body: {
        email: String(formData.get("email") ?? ""),
        token: String(formData.get("token") ?? ""),
        password,
        password_confirmation: confirmation,
      },
      token: "",
    });

    return { error: null, done: result.message };
  } catch (error) {
    if (error instanceof ApiError) {
      const fields = Object.values(error.fieldErrors).flat();
      return { error: fields.length > 0 ? fields.join(" ") : error.message, done: null };
    }

    return { error: t("common.unreachable"), done: null };
  }
}

export type ChangePasswordResult = { ok: boolean; message: string | null; fields?: Record<string, string[]> };

/**
 * Change the password while signed in (staging report, S16). The API checks
 * the current one, signs out every other device and keeps this one; the
 * session cookie stays as it is.
 */
export async function changePassword(current: string, password: string, confirmation: string): Promise<ChangePasswordResult> {
  const t = await getT();

  try {
    const result = await api<{ message: string; signed_out: number }>("/auth/password", {
      method: "PUT",
      body: { current_password: current, password, password_confirmation: confirmation },
    });

    return { ok: true, message: `${result.message} ${t("account.otherDevicesOut", { count: result.signed_out })}` };
  } catch (error) {
    if (error instanceof ApiError) {
      return { ok: false, message: error.message, fields: error.fieldErrors };
    }

    return { ok: false, message: t("common.unreachable") };
  }
}
