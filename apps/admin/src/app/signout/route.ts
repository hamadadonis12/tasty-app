import { cookies } from "next/headers";
import { NextResponse, type NextRequest } from "next/server";

import { API_BASE_URL, SESSION_COOKIE } from "@/lib/api";
import { redirectTarget } from "@/lib/public-url";
import { proofMatches } from "@/lib/signout-proof";
import { traceHeaders } from "@/lib/trace";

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

  // Only the portal's own redirects end a session with a GET (security
  // review L3): they carry a proof made from the token, which another site
  // cannot know. Anything else is sent home, signed in as before.
  if (token && !proofMatches(request.nextUrl.searchParams.get("proof"), token)) {
    return NextResponse.redirect(redirectTarget(request, "/"));
  }

  return endSession(request, token);
}

/** The portal's own scripts (the idle sign-out), from a page of the portal. */
export async function POST(request: NextRequest): Promise<NextResponse> {
  if (!sameSite(request)) {
    return new NextResponse(null, { status: 403 });
  }
  const store = await cookies();
  return endSession(request, store.get(SESSION_COOKIE)?.value);
}

async function endSession(request: NextRequest, token: string | undefined): Promise<NextResponse> {
  if (token && API_BASE_URL !== "") {
    // Best effort: the token may already be dead.
    await fetch(`${API_BASE_URL}/auth/logout`, {
      method: "POST",
      headers: { Accept: "application/json", ...(await traceHeaders()), Authorization: `Bearer ${token}` },
      signal: AbortSignal.timeout(5_000),
    }).catch(() => undefined);
  }

  const reason = request.nextUrl.searchParams.get("reason") === "denied" ? "denied" : "expired";
  const response = NextResponse.redirect(redirectTarget(request, `/login?session=${reason}`));
  response.cookies.delete(SESSION_COOKIE);

  return response;
}

/** The request comes from a page of this portal (its Origin is this host). */
function sameSite(request: NextRequest): boolean {
  const origin = request.headers.get("origin");
  const host = request.headers.get("host");
  if (origin === null || host === null) return false;
  try {
    return new URL(origin).host === host;
  } catch {
    return false;
  }
}
