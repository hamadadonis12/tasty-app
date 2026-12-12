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
      <button type="submit" className="flex min-h-11 w-full items-center rounded-lg px-2 text-left text-sm font-medium text-red-700 hover:bg-red-50">
        {t("src_c_sign_out_button.sign_out")}
      </button>
    </form>
  );
}
