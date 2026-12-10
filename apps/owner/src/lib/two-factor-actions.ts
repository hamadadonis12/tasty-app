"use server";

import QRCode from "qrcode";
import { revalidatePath } from "next/cache";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";

/**
 * Two-step sign-in, switched on and off by the owner from the account page
 * (tracker G-69), through the API's own endpoints - the same ones the admin
 * console uses.
 */
export type TwoFactorState = {
  error: string | null;
  secret?: string;
  uri?: string;
  /** The same URI as a QR code, drawn here as SVG. */
  qrSvg?: string;
  /** Shown once, right after the first code; never again. */
  recoveryCodes?: string[];
  /** Turned off successfully. */
  off?: boolean;
};

async function fieldError(error: unknown): Promise<string> {
  if (error instanceof ApiError) {
    const details = (error.details ?? {}) as Record<string, string[] | undefined>;
    return details.code?.[0] ?? details.password?.[0] ?? details.two_factor?.[0] ?? error.message;
  }
  return (await getT())("common.unreachable");
}

/**
 * Step one: a secret for the authenticator app. Needs the account password,
 * so a stolen session cannot attach its own authenticator and lock the real
 * person out.
 */
export async function startTwoFactor(_state: TwoFactorState, formData: FormData): Promise<TwoFactorState> {
  try {
    const result = await api<{ secret: string; otpauth_uri: string }>("/auth/two-factor", {
      method: "POST",
      body: { password: String(formData.get("password") ?? "") },
    });

    // Drawn on our server from the API's own URI: the secret never goes to
    // a third-party QR service. A failure only costs the picture.
    let qrSvg: string | undefined;
    try {
      qrSvg = await QRCode.toString(result.otpauth_uri, { type: "svg", margin: 1, errorCorrectionLevel: "M" });
    } catch {
      qrSvg = undefined;
    }

    return { error: null, secret: result.secret, uri: result.otpauth_uri, qrSvg };
  } catch (error) {
    return { error: await fieldError(error) };
  }
}

/** Step two: the first code proves the app holds the secret. */
export async function confirmTwoFactor(state: TwoFactorState, formData: FormData): Promise<TwoFactorState> {
  try {
    const result = await api<{ recovery_codes: string[] }>("/auth/two-factor/confirm", {
      method: "POST",
      body: { code: String(formData.get("code") ?? "").trim() },
    });
    revalidatePath("/account");
    // The secret is not kept in the state any more: only the codes, once.
    return { error: null, recoveryCodes: result.recovery_codes };
  } catch (error) {
    return { ...state, error: await fieldError(error) };
  }
}

/** Off again: the password and a current code (or a recovery code). */
export async function disableTwoFactor(_state: TwoFactorState, formData: FormData): Promise<TwoFactorState> {
  try {
    await api("/auth/two-factor", {
      method: "DELETE",
      body: { password: String(formData.get("password") ?? ""), code: String(formData.get("code") ?? "").trim() },
    });
  } catch (error) {
    return { error: await fieldError(error) };
  }

  revalidatePath("/account");
  return { error: null, off: true };
}
