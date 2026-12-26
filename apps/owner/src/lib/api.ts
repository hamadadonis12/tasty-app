import { cookies, headers } from "next/headers";
import { redirect } from "next/navigation";

import { ApiError, type ApiErrorCode } from "./errors";
import { getLocale } from "./i18n/server";
import { signoutUrl } from "./signout-proof";
import { traceHeaders } from "./trace";

/**
 * The one place this portal talks to TastyLife.
 *
 * Every call runs on the server, with the session token read from an
 * httpOnly cookie the browser's JavaScript cannot touch. That is the whole
 * reason for the shape: a portal that kept a bearer token in localStorage
 * hands it to any script that manages to run on the page, and this one is used
 * by restaurant staff on shared machines.
 */
/*
 * No fallback in production (audits AP-18, OP-13): a missing setting used to
 * send every request to 127.0.0.1 and print that address on screen.
 */
export const API_BASE_URL =
  process.env.TASTYLIFE_API_URL ?? (process.env.NODE_ENV === "production" ? "" : "http://127.0.0.1:8000/api/v1");

/** How long one call to the API may take before the page gives up (audits AP-08, NF-124). */
const TIMEOUT_MS = 15_000;

export const SESSION_COOKIE = "tastylife_owner_session";

/**
 * Which branch this owner is working on.
 *
 * Lives here rather than beside the session actions because a `"use server"`
 * module may export nothing but async functions - a single exported constant
 * makes the whole file invalid as a server-actions module, and the build says
 * only that it "has no exports at all".
 */
export const BRANCH_COOKIE = "tastylife_owner_branch";

export { ApiError, type ApiErrorCode } from "./errors";
export { ago, clock, money, shortDateTime, shortTime } from "./format";

/**
 * The person's address, passed on to the API (audits G-162, AP-16).
 *
 * The API is called from this server, so without this every sign-in came
 * from the portal's own address: twenty wrong passwords a minute from anyone
 * locked every user out, and the audit log's "From" was always the portal.
 * Caddy sets X-Forwarded-For to the visitor's address; the API trusts it
 * only from the private network the portal runs on.
 */
async function forwardedFor(): Promise<Record<string, string>> {
  try {
    const incoming = await headers();
    const first = (incoming.get("x-forwarded-for") ?? incoming.get("x-real-ip") ?? "").split(",")[0]?.trim() ?? "";

    return /^[0-9a-fA-F:.]{3,45}$/.test(first) ? { "X-Forwarded-For": first } : {};
  } catch {
    // Outside a request (build time): nobody to forward.
    return {};
  }
}

export async function sessionToken(): Promise<string | undefined> {
  const store = await cookies();
  return store.get(SESSION_COOKIE)?.value;
}

type RequestOptions = {
  method?: string;
  body?: unknown;
  token?: string;
  /** Makes a write safe to retry. */
  idempotencyKey?: string;
  /** Seconds to cache. Omitted means never. */
  revalidate?: number;
};

/**
 * Call the API and return `data`, or throw an {@link ApiError}.
 *
 * Throwing rather than returning a union keeps every page honest: a caller
 * cannot render a value it never received, and a failure that is not handled
 * surfaces as an error boundary rather than as an empty table that looks like
 * "no orders today".
 */
export async function api<T>(path: string, options: RequestOptions = {}): Promise<T> {
  const token = options.token ?? (await sessionToken());
  // A file upload goes as a form; everything else as JSON.
  const isForm = typeof FormData !== "undefined" && options.body instanceof FormData;

  let response: Response;

  try {
    response = await fetch(`${API_BASE_URL}${path}`, {
      method: options.method ?? "GET",
      headers: {
        Accept: "application/json",
        ...(await traceHeaders()),
        ...(await forwardedFor()),
        // The API answers in this language, so its messages match the page.
        "Accept-Language": await getLocale(),
        ...(isForm ? {} : { "Content-Type": "application/json" }),
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
        ...(options.idempotencyKey ? { "Idempotency-Key": options.idempotencyKey } : {}),
      },
      body: options.body === undefined ? undefined : isForm ? (options.body as FormData) : JSON.stringify(options.body),
      cache: options.revalidate === undefined ? "no-store" : undefined,
      next: options.revalidate === undefined ? undefined : { revalidate: options.revalidate },
      signal: AbortSignal.timeout(TIMEOUT_MS),
    });
  } catch {
    // No route to the API at all. Distinguished from a refusal, because the
    // fix is different: start the backend, rather than check a permission.
    // The address is not shown: it is internal (audits NF-141, OP-13).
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

  endedSession(response.status, options.token, token);

  const error = (payload.error ?? {}) as Record<string, unknown>;

  throw new ApiError(
    (error.code as ApiErrorCode) ?? "UNKNOWN",
    (error.message as string) ?? "Something went wrong. Please try again.",
    response.status,
    (error.details as Record<string, unknown>) ?? {},
  );
}

/** A paginated list, with the cursor the backend returned in `meta`. */
export async function apiPage<T>(
  path: string,
  options: RequestOptions = {},
): Promise<{ items: T[]; page: number; perPage: number; total: number | null; meta: Record<string, unknown> }> {
  const token = options.token ?? (await sessionToken());

  const response = await fetch(`${API_BASE_URL}${path}`, {
    method: options.method ?? "GET",
    headers: {
      Accept: "application/json",
        ...(await traceHeaders()),
      ...(await forwardedFor()),
      "Accept-Language": await getLocale(),
      ...(token ? { Authorization: `Bearer ${token}` } : {}),
    },
    cache: "no-store",
    signal: AbortSignal.timeout(TIMEOUT_MS),
  }).catch(() => {
    throw new ApiError("NETWORK_UNAVAILABLE", "Could not reach TastyLife. Try again in a moment.", 0);
  });

  // A proxy error page is not JSON; it must not crash the page (audit AP-08).
  const payload = ((await response.json().catch(() => ({}))) ?? {}) as Record<string, unknown>;

  if (!response.ok) {
    endedSession(response.status, options.token, token);
    const error = (payload.error ?? {}) as Record<string, unknown>;
    throw new ApiError(
      (error.code as ApiErrorCode) ?? "UNKNOWN",
      (error.message as string) ?? "Something went wrong.",
      response.status,
      (error.details as Record<string, unknown>) ?? {},
    );
  }

  const meta = (payload.meta ?? {}) as Record<string, unknown>;

  return {
    items: (payload.data ?? []) as T[],
    page: (meta.page as number) ?? 1,
    perPage: (meta.per_page as number) ?? 20,
    total: (meta.total as number | null) ?? null,
    // Everything else the list came with (a summary, settings).
    meta,
  };
}

/**
 * The session token stopped working (expired, revoked, account suspended):
 * go to the sign-in page instead of showing "could not load" on every panel
 * (audit AP-05). Only for calls made with the session's own token - a sign-in
 * attempt that fails is answered on the form.
 */
function endedSession(status: number, explicitToken: string | undefined, sessionToken: string | undefined): void {
  if (status === 401 && explicitToken === undefined) {
    redirect(signoutUrl("expired", sessionToken));
  }
}
