"use client";

import Link from "next/link";
import { useActionState } from "react";

import { ErrorPanel } from "@/components/ui";
import { AUTH_BUTTON, AUTH_INPUT, AuthFrame, authAside } from "@/components/auth-frame";
import { requestReset } from "@/lib/password";
import { useT } from "@/components/i18n-provider";

export default function ForgotPasswordPage() {
  const t = useT();
  const [state, action, pending] = useActionState(requestReset, { error: null, done: null });

  return (
    <AuthFrame title={t("forgot.title")} intro={t("forgot.intro")} aside={authAside(t)}>

      {state.done ? (
        <p role="status" className="rounded-control border border-emerald-200 bg-success-soft p-3 text-sm text-ink">
          {state.done}
        </p>
      ) : (
        <form action={action} className="space-y-5">
          <div>
            <label htmlFor="email" className="block text-sm font-medium">
              {t("login.email")}
            </label>
            <input
              id="email"
              name="email"
              type="email"
              autoComplete="username"
              required
              className={`mt-1.5 ${AUTH_INPUT}`}
            />
          </div>

          {state.error && <ErrorPanel title={t("forgot.failed")} detail={state.error} />}

          <button type="submit" disabled={pending} className={AUTH_BUTTON}>
            {pending ? t("forgot.pending") : t("forgot.submit")}
          </button>
        </form>
      )}

      <Link href="/login" className="mt-6 inline-flex min-h-10 items-center text-sm font-medium underline-offset-2 hover:underline">
        {t("forgot.back")}
      </Link>
    </AuthFrame>
  );
}
