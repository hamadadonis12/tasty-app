"use client";

import Link from "next/link";
import { useActionState } from "react";

import { setPassword } from "@/lib/password";
import { ErrorPanel } from "./ui";

export function SetPasswordForm({ token, email }: { token: string; email: string }) {
  const [state, action, pending] = useActionState(setPassword, { error: null, done: null });

  if (state.done) {
    return (
      <div className="mt-8 space-y-4">
        <p role="status" className="rounded-xl border border-emerald-200 bg-emerald-50 p-3 text-sm text-emerald-900">
          {state.done}
        </p>
        <Link
          href="/login"
          className="block w-full rounded-xl bg-ink px-4 py-3 text-center text-base font-semibold text-white"
        >
          Sign in
        </Link>
      </div>
    );
  }

  return (
    <form action={action} className="mt-8 space-y-4">
      <input type="hidden" name="token" value={token} />
      <input type="hidden" name="email" value={email} />

      <p className="text-sm">
        For <span className="font-medium">{email}</span>
      </p>

      <div>
        <label htmlFor="password" className="block text-sm font-medium">
          New password
        </label>
        <input
          id="password"
          name="password"
          type="password"
          autoComplete="new-password"
          minLength={10}
          required
          className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-3 text-base"
        />
        <p className="mt-1 text-xs text-black/50">At least 10 characters, with letters and numbers.</p>
      </div>

      <div>
        <label htmlFor="password_confirmation" className="block text-sm font-medium">
          The same again
        </label>
        <input
          id="password_confirmation"
          name="password_confirmation"
          type="password"
          autoComplete="new-password"
          minLength={10}
          required
          className="mt-1 w-full rounded-xl border border-black/15 bg-white px-3 py-3 text-base"
        />
      </div>

      {state.error && <ErrorPanel title="Not set" detail={state.error} />}

      <button
        type="submit"
        disabled={pending}
        className="w-full rounded-xl bg-ink px-4 py-3 text-base font-semibold text-white disabled:opacity-60"
      >
        {pending ? "Saving…" : "Set password"}
      </button>
    </form>
  );
}
