import { cookies } from "next/headers";
import { NextResponse, type NextRequest } from "next/server";

import { API_BASE_URL, SESSION_COOKIE } from "@/lib/api";
import { channelAllowed, socketIdValid } from "@/lib/live";

/**
 * Lets this browser join a private live-update channel (tracker G-20).
 *
 * The live-update server asks for a signature before a browser may listen
 * to a private channel. Only the API can give one, and only to the session's
 * token - which lives in an httpOnly cookie the page cannot read. So the page
 * asks here, and this route asks the API with the token, on the server. The
 * API decides who may hear what (routes/channels.php); this route only
 * refuses early what the console never needs.
 */
export async function POST(request: NextRequest): Promise<NextResponse> {
  // From a page of this console only: another site cannot borrow the session.
  if (!sameSite(request)) return refuse(403);

  const token = (await cookies()).get(SESSION_COOKIE)?.value;
  if (!token || API_BASE_URL === "") return refuse(401);

  let socketId = "";
  let channel = "";
  try {
    // pusher-js posts a form: socket_id=…&channel_name=…
    const form = new URLSearchParams(await request.text());
    socketId = form.get("socket_id") ?? "";
    channel = form.get("channel_name") ?? "";
  } catch {
    return refuse(400);
  }

  if (!socketIdValid(socketId) || !channelAllowed(channel)) return refuse(403);

  let response: Response;
  try {
    response = await fetch(`${API_BASE_URL}/broadcasting/auth`, {
      method: "POST",
      headers: {
        Accept: "application/json",
        "Content-Type": "application/json",
        Authorization: `Bearer ${token}`,
      },
      body: JSON.stringify({ socket_id: socketId, channel_name: channel }),
      cache: "no-store",
      signal: AbortSignal.timeout(10_000),
    });
  } catch {
    return refuse(503);
  }

  if (!response.ok) return refuse(response.status === 401 ? 401 : 403);

  const body = (await response.json().catch(() => null)) as { auth?: unknown } | null;
  if (typeof body?.auth !== "string") return refuse(502);

  // The signature only: nothing else the API said is passed on.
  return NextResponse.json({ auth: body.auth }, { headers: { "Cache-Control": "no-store" } });
}

function refuse(status: number): NextResponse {
  return NextResponse.json({ error: "refused" }, { status, headers: { "Cache-Control": "no-store" } });
}

/** The request comes from a page of this console (its Origin is this host). */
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
