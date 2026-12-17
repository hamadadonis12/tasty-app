"use client";

import Link from "next/link";
import { useActionState } from "react";

import { ErrorPanel } from "@/components/ui";
import { requestReset } from "@/lib/password";
import { useT } from "@/components/i18n-provider";
import { AuthFrame } from "@/components/auth-frame";

export default function ForgotPasswordPage() {
  const t = useT();
  const [state, action, pending] = useActionState(requestReset, { error: null, done: null });

  return (
    <AuthFrame
      title={t("src_forgot_password_page.forgot_your_password")}
      subtitle={t("src_forgot_password_page.enter_the_address_your_account_uses_and_")}
    >

      {state.done ? (
        <p role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-900">
          {state.done}
        </p>
      ) : (
        <form action={action} className="space-y-4">
          <div>
            <label htmlFor="email" className="block text-sm font-medium">
              {t("src_c_owner_invite.email")}
            </label>
            <input
              id="email"
              name="email"
              type="email"
              autoComplete="username"
              required
              className="mt-1 w-full rounded-lg border border-line-strong bg-surface px-3 py-2.5 text-base"
            />
          </div>

          {state.error && <ErrorPanel title={t("src_forgot_password_page.not_sent")} detail={state.error} />}

          <button
            type="submit"
            disabled={pending}
            className="w-full rounded-xl bg-primary px-4 py-3 text-base font-semibold text-on-primary disabled:opacity-60"
          >
            {pending ? t("src_forgot_password_page.sending") : t("src_forgot_password_page.email_me_a_link")}
          </button>
        </form>
      )}

      <Link href="/login" className="mt-6 text-sm underline">
        {t("src_forgot_password_page.back_to_sign_in")}
      </Link>
    </AuthFrame>
  );
}
