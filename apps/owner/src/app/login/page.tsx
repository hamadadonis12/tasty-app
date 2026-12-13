"use client";

import Link from "next/link";
import { useSearchParams } from "next/navigation";
import { Suspense, useActionState, useState } from "react";

import { answerTwoFactor, signIn } from "@/lib/session";
import { ErrorPanel } from "@/components/ui";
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
      <main className="mx-auto flex w-full flex-1 max-w-md flex-col justify-center px-6 py-12">
        <h1 className="text-2xl font-semibold">{t("login.codeTitle")}</h1>
        <p className="mt-1 text-sm text-black/65">{t("login.codeHint")}</p>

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
              className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-3 text-base tracking-widest"
            />
          </div>

          {codeState.error && <ErrorPanel title={t("login.failed")} detail={codeState.error} />}

          <button
            type="submit"
            disabled={answering}
            className="w-full rounded-xl bg-primary px-4 py-3 text-base font-semibold text-on-primary disabled:opacity-60"
          >
            {answering ? t("login.pending") : t("login.verify")}
          </button>
        </form>
      </main>
    );
  }

  return (
    <main className="mx-auto flex w-full flex-1 max-w-md flex-col justify-center px-6 py-12">
      <h1 className="text-2xl font-semibold">TastyLife</h1>
      <p className="mt-1 text-sm text-black/60">{t("login.portal")}</p>

      <form action={action} className="mt-8 space-y-4">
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
            className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-3 text-base"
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
            className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-3 text-base"
          />
        </div>

        {challengeExpired && !state.error && (
          <p role="status" className="rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-900">
            {t("login.challengeExpired")}
          </p>
        )}
        {ended && !state.error && (
          <p role="status" className="rounded-xl bg-amber-50 px-3 py-2 text-sm text-amber-900">
            {t("login.sessionEnded")}
          </p>
        )}
        {state.error && <ErrorPanel title={t("login.failed")} detail={state.error} />}

        <button
          type="submit"
          disabled={pending}
          className="w-full rounded-xl bg-primary px-4 py-3 text-base font-semibold text-on-primary disabled:opacity-60"
        >
          {pending ? t("login.pending") : t("login.submit")}
        </button>
      </form>

      <Link href="/forgot-password" className="mt-4 text-sm underline">
        {t("login.forgot")}
      </Link>
      {/* A restaurant not yet on TastyLife applies here (audit G-120). */}
      <Link href="/apply" className="mt-2 text-sm underline">
        {t("login.apply")}
      </Link>
    </main>
  );
}
