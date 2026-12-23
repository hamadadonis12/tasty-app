import { cookies, headers } from "next/headers";
import { redirect } from "next/navigation";

import { ApiError, type ApiErrorCode } from "./errors";
import { getLocale } from "./i18n/server";
import { signoutUrl } from "./signout-proof";
import { traceHeaders } from "./trace";

/**
 * The one place the fleet portal talks to TastyLife.
 *
 * Every call runs on the server, with the session token read from an
 * httpOnly cookie that page scripts cannot touch: dispatchers work on shared
 * hub computers, and a token in localStorage leaves with the first script
 * that should not be there. Same shape as the restaurant portal's client.
 */
export const API_BASE_URL = process.env.TASTYLIFE_API_URL ?? (process.env.NODE_ENV === "production" ? "" : "http://127.0.0.1:8000/api/v1");

const TIMEOUT_MS = 15_000;

export const SESSION_COOKIE = "tastylife_fleet_session";

export { ApiError, type ApiErrorCode } from "./errors";

/** The visitor's address, passed on so sign-in limits and the audit log see them (G-162). */
async function forwardedFor(): Promise<Record<string, string>> {
  try {
    const incoming = await headers();
    const first = (incoming.get("x-forwarded-for") ?? incoming.get("x-real-ip") ?? "").split(",")[0]?.trim() ?? "";

    return /^[0-9a-fA-F:.]{3,45}$/.test(first) ? { "X-Forwarded-For": first } : {};
  } catch {
    return {};
  }
}

export async function sessionToken(): Promise<string | undefined> {
  return (await cookies()).get(SESSION_COOKIE)?.value;
}

type RequestOptions = {
  method?: string;
  body?: unknown;
  token?: string;
  /** Makes a write safe to retry. */
  idempotencyKey?: string;
};

/** Call the API and return `data`, or throw an {@link ApiError}. */
export async function api<T>(path: string, options: RequestOptions = {}): Promise<T> {
  const token = options.token ?? (await sessionToken());
  let response: Response;

  try {
    response = await fetch(`${API_BASE_URL}${path}`, {
      method: options.method ?? "GET",
      headers: {
        Accept: "application/json",
        // A file upload goes as multipart: fetch sets the boundary itself.
        ...(options.body instanceof FormData ? {} : { "Content-Type": "application/json" }),
        ...(await traceHeaders()),
        ...(await forwardedFor()),
        "Accept-Language": await getLocale(),
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
        ...(options.idempotencyKey ? { "Idempotency-Key": options.idempotencyKey } : {}),
      },
      body: options.body === undefined ? undefined : options.body instanceof FormData ? options.body : JSON.stringify(options.body),
      cache: "no-store",
      signal: AbortSignal.timeout(TIMEOUT_MS),
    });
  } catch {
    throw new ApiError("NETWORK_UNAVAILABLE", "Could not reach TastyLife. Try again in a moment.", 0);
  }

  const text = await response.text();
  let payload: Record<string, unknown> = {};

  if (text.length > 0) {
    try {
      payload = JSON.parse(text) as Record<string, unknown>;
    } catch {
      payload = {};
    }
  }

  if (response.ok) {
    return (payload.data ?? null) as T;
  }

  // An ended session goes to the sign-in page, not "could not load" on every panel.
  if (response.status === 401 && options.token === undefined) {
    redirect(signoutUrl("expired", token));
  }

  const error = (payload.error ?? {}) as Record<string, unknown>;

  throw new ApiError(
    (error.code as ApiErrorCode) ?? "UNKNOWN",
    (error.message as string) ?? "Something went wrong. Please try again.",
    response.status,
    (error.details as Record<string, unknown>) ?? {},
  );
}
