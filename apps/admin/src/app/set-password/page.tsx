import { ForgetLinkAddress, SetPasswordForm } from "@/components/set-password-form";
import { AuthFrame } from "@/components/auth-frame";
import { getT } from "@/lib/i18n/server";

/**
 * Where an invitation or a reset email lands.
 *
 * The token and address come from the link. A server component reads them
 * and hands them to the form as hidden fields, so the page renders without
 * waiting on client-side routing to parse the URL.
 *
 * The token must not leave with a request this page makes (tracker NF-162):
 * the Referer of the page's own scripts and styles carried the whole address
 * to the server's access log. Referrer-Policy is "strict-origin" (see
 * security-headers.ts), and the address is cleared once read.
 */
export default async function SetPasswordPage({
  searchParams,
}: {
  searchParams: Promise<{ token?: string; email?: string; kind?: string }>;
}) {
  const t = await getT();
  const { token = "", email = "", kind = "reset" } = await searchParams;

  return (
    <AuthFrame
      title={kind === "invite" ? t("src_set_password_page.welcome_to_tastylife") : t("src_set_password_page.choose_a_new_password")}
      subtitle={
        kind === "invite"
          ? t("src_set_password_page.choose_the_password_you_will_use_to_sign")
          : t("src_set_password_page.every_device_signed_in_to_your_account_w")
      }
    >
      <ForgetLinkAddress />

      {token === "" || email === "" ? (
        <p className="text-sm text-red-800">
          {t("src_set_password_page.this_link_is_incomplete_open_it_again_fr")}
        </p>
      ) : (
        <SetPasswordForm token={token} email={email} />
      )}
    </AuthFrame>
  );
}
