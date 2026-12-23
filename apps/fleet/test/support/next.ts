/**
 * Next.js and the TastyLife API, stood in for in plain Node (tracker OP-19).
 *
 * Server actions read cookies and headers, redirect and revalidate through
 * `next/*`, and reach the API with `fetch`. These stand-ins record what an
 * action did - which cookie it set, where it sent the person, which request
 * it made - so a test can check it without a Next.js server or an API.
 *
 * Import this first, then load the code under test with `await import(...)`:
 * a module imported statically is linked to the real `next/*` before these
 * mocks exist.
 */
import { mock } from "node:test";

type CookieOptions = Record<string, unknown>;

export const cookieJar = new Map<string, { value: string; options?: CookieOptions }>();
export const requestHeaders = new Map<string, string>();
export const revalidated: string[] = [];
export let searchParams = new URLSearchParams();

export function setSearchParams(query: string): void {
  searchParams = new URLSearchParams(query);
}

/** What `redirect()` throws, as Next.js's own does, so code after it never runs. */
export class Redirect extends Error {
  constructor(readonly to: string) {
    super(`NEXT_REDIRECT ${to}`);
  }
}

mock.module("next/headers", {
  namedExports: {
    cookies: async () => ({
      get: (name: string) => (cookieJar.has(name) ? { name, value: cookieJar.get(name)!.value } : undefined),
      set: (name: string, value: string, options?: CookieOptions) => {
        cookieJar.set(name, { value, options });
      },
      delete: (arg: string | { name: string }) => {
        cookieJar.delete(typeof arg === "string" ? arg : arg.name);
      },
    }),
    headers: async () => new Headers(Object.fromEntries(requestHeaders)),
  },
});

mock.module("next/navigation", {
  namedExports: {
    redirect: (to: string) => {
      throw new Redirect(to);
    },
    useSearchParams: () => searchParams,
    usePathname: () => "/",
    useRouter: () => ({ refresh: () => {}, push: () => {}, replace: () => {} }),
  },
});

mock.module("next/cache", {
  namedExports: {
    revalidatePath: (path: string) => {
      revalidated.push(path);
    },
  },
});

/** One request the code under test made to the API. */
export type ApiCall = {
  method: string;
  path: string;
  body: unknown;
  headers: Record<string, string>;
};

export type ApiAnswer = { status?: number; body?: unknown };

export const apiCalls: ApiCall[] = [];

let answer: (call: ApiCall) => ApiAnswer | Promise<ApiAnswer> = () => ({ status: 200, body: { data: null } });

/** Say how the API answers; the default is an empty success. */
export function apiAnswers(fn: (call: ApiCall) => ApiAnswer | Promise<ApiAnswer>): void {
  answer = fn;
}

globalThis.fetch = (async (input: string | URL | Request, init: RequestInit = {}) => {
  const url = new URL(String(input));
  const raw = init.body;
  const call: ApiCall = {
    method: init.method ?? "GET",
    path: url.pathname.replace(/^\/api\/v1/, "") + url.search,
    body: typeof raw === "string" ? JSON.parse(raw) : raw ?? null,
    headers: Object.fromEntries(new Headers(init.headers).entries()),
  };
  apiCalls.push(call);

  const { status = 200, body = { data: null } } = await answer(call);
  return new Response(JSON.stringify(body), { status, headers: { "content-type": "application/json" } });
}) as typeof fetch;

/** A refusal in the API's error shape. */
export function apiError(status: number, code: string, message: string, details: Record<string, unknown> = {}): ApiAnswer {
  return { status, body: { error: { code, message, details } } };
}

/** Forget everything between tests. */
export function resetNext(): void {
  cookieJar.clear();
  requestHeaders.clear();
  revalidated.length = 0;
  apiCalls.length = 0;
  searchParams = new URLSearchParams();
  answer = () => ({ status: 200, body: { data: null } });
}

/** Run an action that is expected to redirect, and say where to. */
export async function redirectOf(work: () => Promise<unknown>): Promise<string> {
  try {
    await work();
  } catch (error) {
    if (error instanceof Redirect) return error.to;
    throw error;
  }
  throw new Error("Expected a redirect, but the action returned.");
}
