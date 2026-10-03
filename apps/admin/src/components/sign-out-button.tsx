import { signOut } from "@/lib/session";

/**
 * A form rather than a link.
 *
 * Signing out revokes the token on the backend, which is a write, and a write
 * behind a GET is one a browser or a link scanner can make on its own.
 */
export function SignOutButton() {
  return (
    <form action={signOut}>
      <button type="submit" className="rounded-lg border border-black/15 px-3 py-1.5 font-medium">
        Sign out
      </button>
    </form>
  );
}
