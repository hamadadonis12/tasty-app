"use client";

import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { Suspense, useActionState } from "react";

import { answerTwoFactor, signIn } from "@/lib/session";
import { ErrorPanel } from "@/components/ui";
import { useT } from "@/components/i18n-provider";

/**
 * Sign in to the admin console.
 *
 * The form posts to a server action, so the password never travels through
 * client-side JavaScript and the token it returns is written straight into an
 * httpOnly cookie.
 */
export default function LoginPage() {
  // useSearchParams needs a Suspense boundary to prerender.
  return (
    <Suspense>
      <LoginForm />
    </Suspense>
  );
}

function LoginForm() {
  const t = useT();
  const params = useSearchParams();
  const expired = params.get("expired") === "1";
  const session = params.get("session");
  const [state, action, pending] = useActionState(signIn, { error: null });
  const [codeState, answer, answering] = useActionState(answerTwoFactor, { error: null, needsCode: true });

  // The password was right and two-factor is on: ask for the code. An expired
  // challenge comes back here as a fresh page with ?expired=1.
  if (state.needsCode) {
    return (
      <main className="mx-auto flex min-h-screen max-w-md flex-col justify-center px-6 py-12">
        <h1 className="text-2xl font-semibold">{t("login.codeTitle")}</h1>
        <p className="mt-1 text-sm text-black/60">{t("login.codeHint")}</p>

        <form action={answer} className="mt-8 space-y-4">
          <div>
            <label htmlFor="code" className="block text-sm font-medium">
              {t("login.code")}
            </label>
            <input
              id="code"
              name="code"
              inputMode="numeric"
              autoComplete="one-time-code"
              autoFocus
              required
              className="mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-3 text-base tracking-widest"
            />
          </div>

          {codeState.error && <ErrorPanel title={t("src_login_page.could_not_sign_in")} detail={codeState.error} />}

          <button
            type="submit"
            disabled={answering}
            className="w-full rounded-xl bg-primary px-4 py-3 text-base font-semibold text-on-primary disabled:opacity-60"
          >
            {answering ? t("src_login_page.signing_in") : t("login.verify")}
          </button>
        </form>
      </main>
    );
  }

  const shownError =
    state.error ??
    (expired ? t("login.challengeExpired") : null) ??
    (session === "denied" ? t("login.denied") : session === "expired" ? t("login.sessionEnded") : null);

  return (
    <main className="mx-auto flex min-h-screen max-w-md flex-col justify-center px-6 py-12">
      <h1 className="text-2xl font-semibold">{t("src_layout.tastylife")}</h1>
      <p className="mt-1 text-sm text-black/60">{t("src_login_page.admin_console")}</p>

      <form action={action} className="mt-8 space-y-4">
        <div>
          <label htmlFor="identifier" className="block text-sm font-medium">
            {t("src_c_owner_invite.email")}
          </label>
          <input
            id="identifier"
            name="identifier"
            type="email"
            autoComplete="username"
            required
            className="mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-3 text-base"
          />
        </div>

        <div>
          <label htmlFor="password" className="block text-sm font-medium">
            {t("src_login_page.password")}
          </label>
          <input
            id="password"
            name="password"
            type="password"
            autoComplete="current-password"
            required
            className="mt-1 w-full rounded-xl border border-black/15 bg-surface px-3 py-3 text-base"
          />
        </div>

        {shownError && <ErrorPanel title={t("src_login_page.could_not_sign_in")} detail={shownError} />}

        <button
          type="submit"
          disabled={pending}
          className="w-full rounded-xl bg-primary px-4 py-3 text-base font-semibold text-on-primary disabled:opacity-60"
        >
          {pending ? t("src_login_page.signing_in") : t("src_c_set_password_form.sign_in")}
        </button>
      </form>

      <Link href="/forgot-password" className="mt-4 text-sm underline">
        {t("src_forgot_password_page.forgot_your_password")}
      </Link>
    </main>
  );
}
