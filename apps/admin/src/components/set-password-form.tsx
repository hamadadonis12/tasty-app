"use client";

import Link from "next/link";
import { useActionState, useEffect } from "react";

import { setPassword } from "@/lib/password";
import { ErrorPanel } from "./ui";
import { useT } from "@/components/i18n-provider";

export function SetPasswordForm({ token, email }: { token: string; email: string }) {
  const t = useT();
  const [state, action, pending] = useActionState(setPassword, { error: null, done: null });

  /*
   * The link's token is now held by this form; take it out of the address
   * bar and the browser history, which on a shared kitchen machine anyone
   * can open (audit NF-133).
   */
  useEffect(() => {
    window.history.replaceState(null, "", window.location.pathname);
  }, []);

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
          {t("src_c_set_password_form.sign_in")}
        </Link>
      </div>
    );
  }

  return (
    <form action={action} className="mt-8 space-y-4">
      <input type="hidden" name="token" value={token} />
      <input type="hidden" name="email" value={email} />

      <p className="text-sm">
        {t("src_c_set_password_form.for")} <span className="font-medium">{email}</span>
      </p>

      <div>
        <label htmlFor="password" className="block text-sm font-medium">
          {t("src_c_set_password_form.new_password")}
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
        <p className="mt-1 text-xs text-black/65">{t("src_c_set_password_form.at_least_10_characters_with_letters_and_")}</p>
      </div>

      <div>
        <label htmlFor="password_confirmation" className="block text-sm font-medium">
          {t("src_c_set_password_form.the_same_again")}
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

      {state.error && <ErrorPanel title={t("src_c_set_password_form.not_set")} detail={state.error} />}

      <button
        type="submit"
        disabled={pending}
        className="w-full rounded-xl bg-ink px-4 py-3 text-base font-semibold text-white disabled:opacity-60"
      >
        {pending ? t("src_c_restaurant_status.saving") : t("src_c_set_password_form.set_password")}
      </button>
    </form>
  );
}
