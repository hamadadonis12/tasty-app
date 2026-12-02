import { cookies } from "next/headers";
import { NextResponse, type NextRequest } from "next/server";

import { API_BASE_URL, SESSION_COOKIE } from "@/lib/api";

/**
 * End this browser's session and go to the sign-in page.
 *
 * Reached when the API says the token no longer works (audit AP-05) or the account is not an administrator (audit NF-142).
 * A server component cannot delete a cookie while rendering, so pages send
 * the browser here instead.
 */
export async function GET(request: NextRequest): Promise<NextResponse> {
  const store = await cookies();
  const token = store.get(SESSION_COOKIE)?.value;

  if (token && API_BASE_URL !== "") {
    // Best effort: the token may already be dead.
    await fetch(`${API_BASE_URL}/auth/logout`, {
      method: "POST",
      headers: { Accept: "application/json", Authorization: `Bearer ${token}` },
      signal: AbortSignal.timeout(5_000),
    }).catch(() => undefined);
  }

  const reason = request.nextUrl.searchParams.get("reason") === "denied" ? "denied" : "expired";
  const response = NextResponse.redirect(new URL(`/login?session=${reason}`, request.url));
  response.cookies.delete(SESSION_COOKIE);

  return response;
}
