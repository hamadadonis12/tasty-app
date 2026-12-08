import { createHash } from "node:crypto";

/**
 * Proof that a sign-out was asked for by this portal itself (security review
 * L3). Sign-out is reached by a redirect, a plain GET, so another website
 * could otherwise send a browser there and end its session. The portal's own
 * redirects carry this value, derived from the session token, which no other
 * site can know; /signout ends the session only when it matches, or for a
 * same-origin POST.
 */
export function signoutProof(token: string): string {
  return createHash("sha256").update(`tastylife-signout:${token}`).digest("hex").slice(0, 32);
}

/** Where the portal's own code sends a browser to end its session. */
export function signoutUrl(reason: "expired" | "denied", token: string | undefined): string {
  const proof = token === undefined || token === "" ? "" : `&proof=${signoutProof(token)}`;
  return `/signout?reason=${reason}${proof}`;
}

/** Constant-time comparison of two proofs. */
export function proofMatches(given: string | null, token: string): boolean {
  if (given === null) return false;
  const want = signoutProof(token);
  if (given.length !== want.length) return false;
  let diff = 0;
  for (let i = 0; i < want.length; i += 1) diff |= want.charCodeAt(i) ^ given.charCodeAt(i);
  return diff === 0;
}
