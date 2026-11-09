import { signOut } from "@/lib/session";
import { getT } from "@/lib/i18n/server";

/**
 * A form rather than a link.
 *
 * Signing out revokes the token on the backend, which is a write, and a write
 * behind a GET is one a browser or a link scanner can make on its own.
 */
export async function SignOutButton() {
  const t = await getT();
  return (
    <form action={signOut}>
      <button type="submit" className="rounded-lg border border-black/15 px-3 py-1.5 font-medium">
        {t("src_c_sign_out_button.sign_out")}
      </button>
    </form>
  );
}
