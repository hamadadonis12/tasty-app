"use client";

import Link from "next/link";
import { useActionState } from "react";

import { ErrorPanel } from "@/components/ui";
import { requestReset } from "@/lib/password";

export default function ForgotPasswordPage() {
  const [state, action, pending] = useActionState(requestReset, { error: null, done: null });

  return (
    <main className="mx-auto flex min-h-screen max-w-md flex-col justify-center px-6 py-12">
      <h1 className="text-2xl font-semibold">Forgot your password?</h1>
      <p className="mt-1 text-sm text-black/60">
        Enter the address your account uses and we will email you a link to choose a new one.
      </p>

      {state.done ? (
        <p role="status" className="mt-8 rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-900">
          {state.done}
        </p>
      ) : (
        <form action={action} className="mt-8 space-y-4">
          <div>
            <label htmlFor="email" className="block text-sm font-medium">
              Email
            </label>
            <input
              id="email"
              name="email"
              type="email"
              autoComplete="username"
              required
              className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-3 text-base"
            />
          </div>

          {state.error && <ErrorPanel title="Not sent" detail={state.error} />}

          <button
            type="submit"
            disabled={pending}
            className="w-full rounded-xl bg-ink px-4 py-3 text-base font-semibold text-white disabled:opacity-60"
          >
            {pending ? "Sending…" : "Email me a link"}
          </button>
        </form>
      )}

      <Link href="/login" className="mt-6 text-sm underline">
        Back to sign in
      </Link>
    </main>
  );
}
