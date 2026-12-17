import type { NextRequest } from "next/server";

/**
 * The address the visitor used, for a redirect. Behind Caddy the server
 * itself listens on 0.0.0.0:3000 and request.url carries that address: a
 * redirect built from it sent people to "https://0.0.0.0:3000/login", which
 * no browser can open. The visitor's host comes from X-Forwarded-Host (set
 * by Caddy) or Host; a value that is not a plain host name is not trusted.
 */
export function publicUrl(headers: Pick<Headers, "get">, path: string, fallbackOrigin: string): string {
  const host = (headers.get("x-forwarded-host") ?? headers.get("host") ?? "").split(",")[0]?.trim() ?? "";
  const proto = (headers.get("x-forwarded-proto") ?? "").split(",")[0]?.trim() === "http" ? "http" : "https";

  if (!/^[a-z0-9.-]+(:\d{1,5})?$/i.test(host) || host.startsWith("0.0.0.0")) {
    return new URL(path, fallbackOrigin).toString();
  }

  return `${proto}://${host}${path}`;
}

export function redirectTarget(request: NextRequest, path: string): string {
  return publicUrl(request.headers, path, request.nextUrl.origin);
}
