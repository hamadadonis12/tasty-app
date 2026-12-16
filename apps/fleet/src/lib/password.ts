"use server";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";

export type PasswordState = { error: string | null; done: string | null };

/** "Forgot password": the API answers the same whether or not the address has an account. */
export async function requestReset(_state: PasswordState, formData: FormData): Promise<PasswordState> {
  const email = String(formData.get("email") ?? "").trim();
  const t = await getT();

  if (email === "") return { error: t("forgot.enterEmail"), done: null };

  try {
    const result = await api<{ message: string }>("/auth/password/forgot", { method: "POST", body: { email }, token: "" });
    return { error: null, done: result.message };
  } catch (error) {
    return { error: error instanceof ApiError ? error.message : t("common.unreachable"), done: null };
  }
}

/** The invitation or reset link's last step. */
export async function setPassword(_state: PasswordState, formData: FormData): Promise<PasswordState> {
  const password = String(formData.get("password") ?? "");
  const confirmation = String(formData.get("password_confirmation") ?? "");
  const t = await getT();

  if (password !== confirmation) return { error: t("setPassword.mismatch"), done: null };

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
