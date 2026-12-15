"use client";

import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { Suspense, useActionState, useState } from "react";

import { answerTwoFactor, signIn } from "@/lib/session";
import { ErrorPanel } from "@/components/ui";
import { AUTH_BUTTON, AUTH_INPUT, AuthFrame, authAside } from "@/components/auth-frame";
import { useT } from "@/components/i18n-provider";

/**
 * Sign in to the restaurant portal.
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
  const [state, action, pending] = useActionState(signIn, { error: null });
  const [codeState, answer, answering] = useActionState(answerTwoFactor, { error: null, needsCode: true });
  // Held here, not left to the browser: React empties a form after its
  // action runs, and a wrong password also wiped the email (staging report,
  // item 18). The password box is still emptied, on purpose.
  const [identifier, setIdentifier] = useState("");
  // Sent here when the session stopped working (audit OP-09 / AP-05).
  const ended = params.get("session") === "expired";
  const challengeExpired = params.get("expired") === "1";

  // The password was right and two-step login is on (audit OP-10).
  if (state.needsCode) {
    return (
      <AuthFrame title={t("login.codeTitle")} intro={t("login.codeHint")} aside={authAside(t)}>
        <form action={answer} className="space-y-5">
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
              className={`mt-1.5 ${AUTH_INPUT} tabular-nums`}
            />
          </div>

          {codeState.error && <ErrorPanel title={t("login.failed")} detail={codeState.error} />}

          <button type="submit" disabled={answering} className={AUTH_BUTTON}>
            {answering ? t("login.pending") : t("login.verify")}
          </button>
        </form>
      </AuthFrame>
    );
  }

  return (
    <AuthFrame title={t("login.title")} intro={t("login.intro")} aside={authAside(t)}>
      <form action={action} className="space-y-5">
        <div>
          <label htmlFor="identifier" className="block text-sm font-medium">
            {t("login.email")}
          </label>
          <input
            id="identifier"
            name="identifier"
            type="email"
            autoComplete="username"
            required
            value={identifier}
            onChange={(event) => setIdentifier(event.target.value)}
            className={`mt-1.5 ${AUTH_INPUT}`}
          />
        </div>

        <div>
          <label htmlFor="password" className="block text-sm font-medium">
            {t("login.password")}
          </label>
          <input
            id="password"
            name="password"
            type="password"
            autoComplete="current-password"
            required
            className={`mt-1.5 ${AUTH_INPUT}`}
          />
        </div>

        {challengeExpired && !state.error && (
          <p role="status" className="rounded-control bg-warning-soft px-3 py-2 text-sm text-ink">
            {t("login.challengeExpired")}
          </p>
        )}
        {ended && !state.error && (
          <p role="status" className="rounded-control bg-warning-soft px-3 py-2 text-sm text-ink">
            {t("login.sessionEnded")}
          </p>
        )}
        {state.error && <ErrorPanel title={t("login.failed")} detail={state.error} />}

        <button type="submit" disabled={pending} className={AUTH_BUTTON}>
          {pending ? t("login.pending") : t("login.submit")}
        </button>
      </form>

      <div className="mt-6 flex flex-col items-start gap-1 border-t border-line pt-5 text-sm">
        <Link href="/forgot-password" className="inline-flex min-h-10 items-center font-medium text-ink underline-offset-2 hover:underline">
          {t("login.forgot")}
        </Link>
        {/* A restaurant not yet on TastyLife applies here (audit G-120). */}
        <Link href="/apply" className="inline-flex min-h-10 items-center font-medium text-brand-text underline-offset-2 hover:underline">
          {t("login.apply")}
        </Link>
      </div>
    </AuthFrame>
  );
}
