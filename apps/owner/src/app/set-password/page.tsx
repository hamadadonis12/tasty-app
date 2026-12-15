import { ForgetLinkAddress, SetPasswordForm } from "@/components/set-password-form";
import { getT } from "@/lib/i18n/server";
import { AuthFrame, authAside } from "@/components/auth-frame";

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
  const { token = "", email = "", kind = "reset" } = await searchParams;
  const t = await getT();

  return (
    <AuthFrame
      title={kind === "invite" ? t("setPassword.welcome") : t("setPassword.choose")}
      intro={kind === "invite" ? t("setPassword.introInvite") : t("setPassword.introReset")}
      aside={authAside(t)}
    >
      <ForgetLinkAddress />

      {token === "" || email === "" ? (
        <p className="text-sm font-medium text-danger">
          {t("setPassword.incomplete")}
        </p>
      ) : (
        <SetPasswordForm token={token} email={email} />
      )}
    </AuthFrame>
  );
}
