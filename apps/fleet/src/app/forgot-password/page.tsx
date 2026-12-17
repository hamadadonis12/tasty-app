import type { Metadata } from "next";

import { AuthFrame } from "@/components/auth-frame";
import { ForgotForm } from "@/components/password-forms";
import { getT } from "@/lib/i18n/server";

export const metadata: Metadata = { title: "Reset your password" };

export default async function ForgotPasswordPage() {
  const t = await getT();
  return (
    <AuthFrame title={t("forgot.title")} intro={t("forgot.intro")} t={t}>
      <ForgotForm />
    </AuthFrame>
  );
}
