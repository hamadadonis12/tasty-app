"use server";

import { ApiError, api } from "./api";

export type PasswordState = { error: string | null; done: string | null };

/**
 * Ask for a reset link.
 *
 * The API answers the same whether or not the address has an account, and so
 * does this page - it never says "no such user", which would turn the form
 * into a way to find out who has an administrator account.
 */
export async function requestReset(
  _state: PasswordState,
  formData: FormData,
): Promise<PasswordState> {
  const email = String(formData.get("email") ?? "").trim();

  if (email === "") return { error: "Enter your email address.", done: null };

  try {
    const result = await api<{ message: string }>("/auth/password/forgot", {
      method: "POST",
      body: { email },
      token: "",
    });

    return { error: null, done: result.message };
  } catch (error) {
    return {
      error: error instanceof ApiError ? error.message : "Could not reach TastyLife. Try again.",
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

  if (password !== confirmation) {
    return { error: "The two passwords do not match.", done: null };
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

    return { error: "Could not reach TastyLife. Try again.", done: null };
  }
}
