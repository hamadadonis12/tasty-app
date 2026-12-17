import type { Metadata } from "next";

import { AuthFrame } from "@/components/auth-frame";
import { LoginForm } from "@/components/login-form";
import { getT } from "@/lib/i18n/server";

export const metadata: Metadata = { title: "Sign in" };

export default async function LoginPage({ searchParams }: { searchParams: Promise<{ session?: string }> }) {
  const { session } = await searchParams;
  const t = await getT();
  const notice = session === "expired" ? t("login.expired") : session === "denied" ? t("login.denied") : null;

  return (
    <AuthFrame title={t("login.title")} intro={t("login.intro")} t={t}>
      <LoginForm notice={notice} />
    </AuthFrame>
  );
}
