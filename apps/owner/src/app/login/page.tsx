"use client";

import Link from "next/link";
import { useActionState } from "react";

import { signIn } from "@/lib/session";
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
  const t = useT();
  const [state, action, pending] = useActionState(signIn, { error: null });

  return (
    <main className="mx-auto flex min-h-screen max-w-md flex-col justify-center px-6 py-12">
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

        {state.error && <ErrorPanel title={t("login.failed")} detail={state.error} />}

        <button
          type="submit"
          disabled={pending}
          className="w-full rounded-xl bg-ink px-4 py-3 text-base font-semibold text-white disabled:opacity-60"
        >
          {pending ? t("login.pending") : t("login.submit")}
        </button>
      </form>

      <Link href="/forgot-password" className="mt-4 text-sm underline">
        {t("login.forgot")}
      </Link>

      <p className="mt-8 text-xs text-black/50">
        {t("login.demoNote")}
      </p>
    </main>
  );
}
