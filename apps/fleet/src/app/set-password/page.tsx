import type { Metadata } from "next";

import { AuthFrame } from "@/components/auth-frame";
import { ForgetLinkAddress, SetPasswordForm } from "@/components/password-forms";
import { getT } from "@/lib/i18n/server";

export const metadata: Metadata = { title: "Choose a password" };

/**
 * Where an invitation or a reset email lands. The token never leaves with a
 * request this page makes (NF-162): Referrer-Policy is strict-origin, and the
 * address is cleared once read.
 */
export default async function SetPasswordPage({ searchParams }: { searchParams: Promise<{ token?: string; email?: string; kind?: string }> }) {
  const { token = "", email = "", kind = "reset" } = await searchParams;
  const t = await getT();

  return (
    <AuthFrame
      title={kind === "invite" ? t("setPassword.welcome") : t("setPassword.choose")}
      intro={kind === "invite" ? t("setPassword.introInvite") : t("setPassword.introReset")}
      t={t}
    >
      <ForgetLinkAddress />
      {token === "" || email === "" ? (
        <p className="notice notice-error m-0">{t("setPassword.incomplete")}</p>
      ) : (
        <SetPasswordForm token={token} email={email} />
      )}
    </AuthFrame>
  );
}
