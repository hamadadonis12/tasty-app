"use server";

import QRCode from "qrcode";
import { redirect } from "next/navigation";

import { ApiError, api } from "./api";
import { getT } from "./i18n/server";

export type SetupState = {
  error: string | null;
  secret?: string;
  uri?: string;
  /** The same URI as a QR code, drawn here as SVG (audit AP-11). */
  qrSvg?: string;
  recoveryCodes?: string[];
};

function fieldError(error: unknown): string | null {
  if (error instanceof ApiError) {
    const details = error.details as Record<string, string[] | undefined>;
    return details.code?.[0] ?? details.password?.[0] ?? details.two_factor?.[0] ?? error.message;
  }
  return null;
}

/**
 * Step one: a secret for the authenticator app.
 *
 * Needs the account password, so a stolen session cannot attach its own
 * authenticator and lock the real person out (audit NF-005).
 */
export async function startTwoFactor(_state: SetupState, formData: FormData): Promise<SetupState> {
  try {
    const result = await api<{ secret: string; otpauth_uri: string }>("/auth/two-factor", {
      method: "POST",
      body: { password: String(formData.get("password") ?? "") },
    });
    // Drawn on the server from the API's own URI, so nothing leaves for a
    // third-party QR service. A failure only costs the picture.
    let qrSvg: string | undefined;
    try {
      qrSvg = await QRCode.toString(result.otpauth_uri, { type: "svg", margin: 1, errorCorrectionLevel: "M" });
    } catch {
      qrSvg = undefined;
    }

    return { error: null, secret: result.secret, uri: result.otpauth_uri, qrSvg };
  } catch (error) {
    return { error: fieldError(error) ?? (await getT())("common.unreachable") };
  }
}

/** Step two: the first code proves the app holds the secret. */
export async function confirmTwoFactor(state: SetupState, formData: FormData): Promise<SetupState> {
  const code = String(formData.get("code") ?? "").trim();

  try {
    const result = await api<{ recovery_codes: string[] }>("/auth/two-factor/confirm", {
      method: "POST",
      body: { code },
    });
    return { error: null, recoveryCodes: result.recovery_codes };
  } catch (error) {
    return { ...state, error: fieldError(error) ?? (await getT())("common.unreachable") };
  }
}

export async function disableTwoFactor(_state: SetupState, formData: FormData): Promise<SetupState> {
  try {
    await api("/auth/two-factor", {
      method: "DELETE",
      body: { password: String(formData.get("password") ?? ""), code: String(formData.get("code") ?? "").trim() },
    });
  } catch (error) {
    return { error: fieldError(error) ?? (await getT())("common.unreachable") };
  }

  redirect("/security");
}
